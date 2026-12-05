'use client'

import type { ParticipantActionResult } from '#/modules/participant-session/action-result'

import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import {
    clearParticipantOperationContext,
    getParticipantAccessBlock,
    reconcileParticipantOperationOwner,
    setParticipantAccessBlock,
} from '#/modules/participant-session/operation-context'
import { readSessionIdentity } from '#/modules/participant-session/read-session'
import {
    cookieLoginSinceLogout,
    notifyCookieChange,
    publishParticipantSession,
    subscribeCookieChange,
    subscribeParticipantSession,
} from '#/modules/participant-session/session-sync'
import { signOutAction } from '@/participant-actions'

type SessionState =
    | {
          email: string
          generation: number
          ownerUserId: string
          roles: readonly string[]
          status: 'authenticated'
      }
    | { status: 'expired' | 'loading' | 'revokeUnconfirmed' | 'signedOut' | 'unavailable' }

async function ownerPreconditionFailed(response: Response) {
    if (response.status !== 409 && response.status !== 428) {
        return false
    }

    try {
        const payload: unknown = await response.clone().json()

        return (
            typeof payload === 'object' &&
            payload !== null &&
            'error' in payload &&
            typeof payload.error === 'object' &&
            payload.error !== null &&
            'code' in payload.error &&
            ((response.status === 409 &&
                (payload.error.code === 'participant_owner_mismatch' ||
                    payload.error.code === 'session_context_changed')) ||
                (response.status === 428 &&
                    payload.error.code === 'participant_owner_precondition_required'))
        )
    } catch {
        return false
    }
}

/**
 * Session state and actions for one cookie-backed boundary. No retries.
 *
 * The checks before and after a protected operation, the owner revision and the session read
 * sequence are deliberate: they stop an operation that started for a previous identity and never
 * let a stale response restore access.
 */
export function useParticipantSessionController(requireVerification = false) {
    const [state, setState] = useState<SessionState>({ status: 'loading' })
    const revision = useRef(0)
    const verifiedOwner = useRef<string | null>(null)
    const sessionReadSequence = useRef(0)
    const activeOperation = useRef<Promise<undefined> | null>(null)
    const signingOut = useRef(false)
    const blocked = useRef(requireVerification)

    const acceptOwner = useCallback(
        (
            ownerUserId: string,
            email: string,
            roles: readonly string[],
            afterVerification: boolean,
        ) => {
            const ownerChanged =
                verifiedOwner.current !== null && verifiedOwner.current !== ownerUserId
            const accessRestored = blocked.current

            if (ownerChanged) {
                revision.current += 1
                clearParticipantOperationContext()
            }

            verifiedOwner.current = ownerUserId
            reconcileParticipantOperationOwner(ownerUserId)
            blocked.current = false
            setParticipantAccessBlock(null)
            setState({
                status: 'authenticated',
                ownerUserId,
                email,
                roles,
                generation: revision.current,
            })

            if (afterVerification || ownerChanged || accessRestored) {
                publishParticipantSession(
                    { status: 'authenticated', ownerUserId, email, roles },
                    revision,
                )
            }
        },
        [],
    )

    const readSession = useCallback(
        async (afterVerification = false) => {
            // После гостевого 401 проверяем сессию снова; после незавершённого выхода нужен вход по коду.
            if (
                blocked.current &&
                !afterVerification &&
                (requireVerification ||
                    signingOut.current ||
                    getParticipantAccessBlock() !== 'expired')
            ) {
                return null
            }

            const currentRevision = revision.current
            const currentRead = ++sessionReadSequence.current

            try {
                const identity = await readSessionIdentity()

                if (
                    currentRevision !== revision.current ||
                    currentRead !== sessionReadSequence.current
                ) {
                    return null
                }

                if (identity.status === 'expired') {
                    // Запоздалый GET не меняет cookie: здесь блокируется только доступ вкладки.
                    revision.current += 1
                    blocked.current = true
                    setParticipantAccessBlock('expired')
                    setState({ status: 'expired' })
                    publishParticipantSession({ status: 'expired' }, revision)
                    return null
                }

                const { owner } = identity

                if (owner !== null) {
                    acceptOwner(owner.id, owner.email, owner.roles, afterVerification)
                    return owner.id
                }
            } catch {
                // Neither a failed read nor a client cookie proves current access.
            }

            if (
                currentRevision === revision.current &&
                currentRead === sessionReadSequence.current
            ) {
                setState({ status: 'unavailable' })
            }
            return null
        },
        [acceptOwner, requireVerification],
    )

    useEffect(() => {
        // Шапка и границы страниц скрывают данные одновременно, даже пока DELETE ещё выполняется.
        const unsubscribe = subscribeParticipantSession(revision, (change) => {
            revision.current += 1
            blocked.current = change.status !== 'authenticated'

            if (change.status === 'authenticated') {
                verifiedOwner.current = change.ownerUserId
                reconcileParticipantOperationOwner(change.ownerUserId)
            }

            setState(
                change.status === 'authenticated'
                    ? { ...change, generation: revision.current }
                    : change,
            )
        })
        const unsubscribeCookie = subscribeCookieChange((change) => {
            revision.current += 1
            blocked.current = true

            if (change === 'login') {
                setState({ status: 'loading' })
                void readSession(true)
            } else {
                clearParticipantOperationContext()
                const status = change === 'signingOut' ? 'loading' : change
                setParticipantAccessBlock(status === 'loading' ? 'revokeUnconfirmed' : status)
                setState({ status })
            }
        })
        const accessBlock = requireVerification ? 'expired' : getParticipantAccessBlock()

        if (accessBlock === 'signedOut' && cookieLoginSinceLogout()) {
            void readSession(true)
        } else if (accessBlock !== null) {
            blocked.current = true
            // oxlint-disable-next-line react/set-state-in-effect -- Synchronize tab storage after hydration; the server cannot read sessionStorage.
            setState({ status: accessBlock })
        } else {
            void readSession()
        }
        return () => {
            unsubscribeCookie()
            unsubscribe()
            revision.current += 1
        }
    }, [readSession, requireVerification])

    const signOut = useCallback(async () => {
        if (signingOut.current) {
            return
        }

        signingOut.current = true
        revision.current += 1
        blocked.current = true
        clearParticipantOperationContext()
        // Persist the local access block even if the response/cookie is lost.
        // Only a fresh code verification may remove it.
        setParticipantAccessBlock('revokeUnconfirmed')
        setState({ status: 'loading' })
        publishParticipantSession({ status: 'loading' }, revision)

        notifyCookieChange('signingOut')

        let confirmed = false

        try {
            const result = await signOutAction()
            confirmed = result.confirmed
        } catch {
            // The server revoke outcome is unknown; do not claim confirmation.
        } finally {
            signingOut.current = false
            const status = confirmed ? 'signedOut' : 'revokeUnconfirmed'
            setParticipantAccessBlock(status)
            setState({ status })
            publishParticipantSession({ status }, revision)
            notifyCookieChange(status)
        }
        return confirmed ? 'signedOut' : 'revokeUnconfirmed'
    }, [])

    const runProtected = useCallback(
        async <T extends ParticipantActionResult<unknown> | Response>(
            ownerUserId: string,
            operation: () => Promise<T>,
            options?: { waitForIdle: boolean },
        ) => {
            const currentRevision = revision.current

            if (options?.waitForIdle) {
                while (activeOperation.current) {
                    await activeOperation.current
                }
            }

            if (
                activeOperation.current ||
                blocked.current ||
                currentRevision !== revision.current
            ) {
                return null
            }

            const lock = Promise.withResolvers<undefined>()
            activeOperation.current = lock.promise

            try {
                // Always check the server before work, including after a previous login.
                const currentOwner = await readSession()

                if (currentOwner !== ownerUserId || currentRevision !== revision.current) {
                    return null
                }

                const response = await operation()

                if (currentRevision !== revision.current) {
                    return null
                }

                const ownerChanged =
                    response instanceof Response
                        ? await ownerPreconditionFailed(response)
                        : response.kind !== 'accepted' &&
                          [
                              'participant_owner_mismatch',
                              'participant_owner_precondition_required',
                              'session_context_changed',
                          ].includes(response.error.code)

                if (currentRevision !== revision.current) {
                    return null
                }

                if (ownerChanged) {
                    revision.current += 1
                    clearParticipantOperationContext()
                    // Unmount old-owner PII before reconciliation, including when
                    // the next identity lookup fails. Never revoke the new owner.
                    setState({ status: 'loading' })
                    publishParticipantSession({ status: 'loading' }, revision)
                    await readSession()
                    return null
                }

                if (response.status !== 401) {
                    const responseOwner = await readSession()

                    if (responseOwner !== ownerUserId || currentRevision !== revision.current) {
                        return null
                    }
                }

                if (response.status === 401) {
                    revision.current += 1
                    blocked.current = true
                    setParticipantAccessBlock('expired')
                    setState({ status: 'expired' })
                    publishParticipantSession({ status: 'expired' }, revision)

                    return null
                }
                return response
            } finally {
                activeOperation.current = null
                lock.resolve(undefined)
            }
        },
        [readSession],
    )

    const ownerUserId = state.status === 'authenticated' ? state.ownerUserId : null
    const email = state.status === 'authenticated' ? state.email : undefined
    const access = useMemo(
        () =>
            ownerUserId === null
                ? null
                : { ownerUserId, email, runProtected, runAction: runProtected },
        [ownerUserId, email, runProtected],
    )

    return { access, readSession, signOut, state }
}

'use client'

import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

import {
    clearParticipantOperationContext,
    getParticipantAccessBlock,
    reconcileParticipantOperationOwner,
    setParticipantAccessBlock,
} from '#/modules/participant-session/operation-context'

type SessionState =
    | { generation: number; ownerUserId: string; status: 'authenticated' }
    | { status: 'expired' | 'loading' | 'revokeUnconfirmed' | 'signedOut' | 'unavailable' }

const sessionRequest = { credentials: 'same-origin', cache: 'no-store' } as const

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
            ((response.status === 409 && payload.error.code === 'participant_owner_mismatch') ||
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
export function useParticipantSessionController() {
    const [state, setState] = useState<SessionState>({ status: 'loading' })
    const revision = useRef(0)
    const sessionReadSequence = useRef(0)
    const busy = useRef(false)
    const signingOut = useRef(false)
    const blocked = useRef(false)

    const readSession = useCallback(async (afterVerification = false) => {
        if (blocked.current && !afterVerification) {
            return null
        }

        const currentRevision = revision.current
        const currentRead = ++sessionReadSequence.current

        try {
            const response = await fetch('/api/participant/session', sessionRequest)

            if (
                currentRevision !== revision.current ||
                currentRead !== sessionReadSequence.current
            ) {
                return null
            }

            if (response.status === 401) {
                // The fixed GET handler deletes the HttpOnly cookie on 401.
                blocked.current = true
                setParticipantAccessBlock('expired')
                setState({ status: 'expired' })
                return null
            }

            if (response.status === 200) {
                const identity: unknown = await response.json()

                if (
                    currentRevision === revision.current &&
                    currentRead === sessionReadSequence.current &&
                    typeof identity === 'object' &&
                    identity !== null &&
                    'user' in identity &&
                    typeof identity.user === 'object' &&
                    identity.user !== null &&
                    'id' in identity.user &&
                    typeof identity.user.id === 'string' &&
                    identity.user.id !== ''
                ) {
                    const ownerUserId = identity.user.id
                    reconcileParticipantOperationOwner(ownerUserId)
                    blocked.current = false
                    setParticipantAccessBlock(null)
                    setState({ status: 'authenticated', ownerUserId, generation: currentRevision })
                    return ownerUserId
                }
            }
        } catch {
            // Neither a failed read nor a client cookie proves current access.
        }

        if (currentRevision === revision.current && currentRead === sessionReadSequence.current) {
            setState({ status: 'unavailable' })
        }
        return null
    }, [])

    useEffect(() => {
        const accessBlock = getParticipantAccessBlock()

        if (accessBlock !== null) {
            blocked.current = true
            // oxlint-disable-next-line react/set-state-in-effect -- Synchronize tab storage after hydration; the server cannot read sessionStorage.
            setState({ status: accessBlock })
        } else {
            void readSession()
        }
        return () => {
            revision.current += 1
        }
    }, [readSession])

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

        let confirmed = false

        try {
            const response = await fetch('/api/participant/session', {
                ...sessionRequest,
                method: 'DELETE',
            })
            confirmed = response.status === 204 || response.status === 401
        } catch {
            // The server revoke outcome is unknown; do not claim confirmation.
        } finally {
            signingOut.current = false
            const status = confirmed ? 'signedOut' : 'revokeUnconfirmed'
            setParticipantAccessBlock(status)
            setState({ status })
        }
    }, [])

    const runProtected = useCallback(
        async (ownerUserId: string, operation: () => Promise<Response>) => {
            if (busy.current || blocked.current) {
                return null
            }

            busy.current = true
            const currentRevision = revision.current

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

                const ownerChanged = await ownerPreconditionFailed(response)

                if (currentRevision !== revision.current) {
                    return null
                }

                if (ownerChanged) {
                    revision.current += 1
                    clearParticipantOperationContext()
                    // Unmount old-owner PII before reconciliation, including when
                    // the next identity lookup fails. Never revoke the new owner.
                    setState({ status: 'loading' })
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
                    const expiredRevision = revision.current
                    blocked.current = true
                    setParticipantAccessBlock('expired')
                    // Wait for cleanup before offering login: a delayed cookie
                    // deletion must not overwrite a newly verified session.
                    setState({ status: 'loading' })

                    // A protected handler must clear its cookie on 401. Also pass
                    // through the existing fixed revoke handler to drop local access.
                    try {
                        await fetch('/api/participant/session', {
                            ...sessionRequest,
                            method: 'DELETE',
                        })
                    } catch {
                        // Keep the tab blocked even if cookie deletion is not received.
                    }

                    if (revision.current === expiredRevision) {
                        setState({ status: 'expired' })
                    }

                    return null
                }
                return response
            } finally {
                busy.current = false
            }
        },
        [readSession],
    )

    const ownerUserId = state.status === 'authenticated' ? state.ownerUserId : null
    const access = useMemo(
        () => (ownerUserId === null ? null : { ownerUserId, runProtected }),
        [ownerUserId, runProtected],
    )

    return { access, readSession, signOut, state }
}

'use client'

import type { RegistrationCreateRequest, RegistrationResponse } from '@repo/api'

import type { Messages } from '#/i18n/messages'
import type { RegistrationOperationContext } from '#/modules/registration/registration-operation'
import type { RegistrationErrorInterpretation } from '@/[locale]/(public)/events/[id]/registration/_components/registration-errors'

import { zRegistrationResponse } from '@repo/api/schemas'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'

import { clearParticipantOperationContext } from '#/modules/participant-session/operation-context'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import {
    readRegistrationOperationContext,
    saveAcceptedRegistrationOperation,
    saveRegistrationOperationContext,
} from '#/modules/registration/registration-operation'
import { interpretRegistrationError } from '@/[locale]/(public)/events/[id]/registration/_components/registration-errors'

type SubmissionState =
    | ({ error: RegistrationErrorInterpretation } & { status: 'error' })
    | { httpStatus: 200 | 201; response: RegistrationResponse; status: 'success' }
    | { status: 'idle' }
    | { status: 'owner-changed' }
    | { status: 'storage-unavailable' }
    | { status: 'submitting' }

type RecoveryMode = 'accepted' | 'active' | 'available' | 'conflict' | 'other-event'

interface Operation {
    body: RegistrationCreateRequest
    key: string
}

interface SubmitGuard {
    lifetime: number
    ownerUserId: string
}

function emptyRegistrationBody(eventId: string): RegistrationCreateRequest {
    return { eventId, participants: [{ name: '', email: '' }] }
}

function unknownRegistrationError(
    labels: Messages['registration'],
): RegistrationErrorInterpretation {
    return {
        code: null,
        disposition: 'unknown',
        fieldEmailIndexes: [],
        message: labels.submissionUnavailable,
    }
}

async function readRegistrationResponse(response: Response) {
    try {
        const parsed = zRegistrationResponse.safeParse(await response.json())
        return parsed.success ? parsed.data : null
    } catch {
        return null
    }
}

async function readRegistrationError(
    response: Response,
    labels: Messages['registration'],
    body: RegistrationCreateRequest,
    locale: 'en' | 'ru',
) {
    return interpretRegistrationError(response, labels, body.participants, locale)
}

function newRegistrationKey(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID()
    }

    // На HTTP-стенде randomUUID недоступен. Формируем UUID v4 из криптографических байтов.
    const bytes = crypto.getRandomValues(new Uint8Array(16))
    bytes[6] = (bytes[6]! & 0x0f) | 0x40
    bytes[8] = (bytes[8]! & 0x3f) | 0x80
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('')
    return [
        hex.slice(0, 8),
        hex.slice(8, 12),
        hex.slice(12, 16),
        hex.slice(16, 20),
        hex.slice(20),
    ].join('-')
}

/**
 * Submission, retry and recovery lifecycle of one registration attempt.
 *
 * The owner/lifetime guards and the sessionStorage context are the reason this is stateful: a
 * delayed answer must never reach the form of another owner, and an uncertain outcome must be
 * replayed with the same key and the same body.
 */
export function useRegistrationOperation({
    eventId,
    initialMode = 'self',
    labels,
    locale,
    onFieldError,
    onRestoreForm,
    visibleBody,
}: {
    eventId: string
    initialMode?: 'group' | 'self'
    labels: Messages['registration']
    locale: 'en' | 'ru'
    visibleBody: RegistrationCreateRequest
    onFieldError: (index: number, message: string) => void
    onRestoreForm: (body: RegistrationCreateRequest) => void
}) {
    const session = useParticipantSession()
    const [submission, setSubmission] = useState<SubmissionState>({ status: 'idle' })
    const [cooldownUntil, setCooldownUntil] = useState<number | null>(null)
    const [cooldownNow, setCooldownNow] = useState<number | null>(null)
    const [recoveryContext, setRecoveryContext] = useState<RegistrationOperationContext | null>(
        null,
    )
    const [recoveryMode, setRecoveryMode] = useState<RecoveryMode | null>(null)
    const [acceptedStorageWarning, setAcceptedStorageWarning] = useState(false)
    const [originalOperation, setOriginalOperation] = useState<Operation | null>(null)
    const pendingOperation = useRef<Operation | null>(null)
    const inFlight = useRef(false)
    const mounted = useRef(true)
    const lifetime = useRef(0)
    const activeOwner = useRef(session.ownerUserId)
    const recoveryRead = useRef(false)

    useLayoutEffect(() => {
        mounted.current = true

        return () => {
            mounted.current = false
            lifetime.current += 1
        }
    }, [])

    useLayoutEffect(() => {
        if (activeOwner.current !== session.ownerUserId) {
            lifetime.current += 1
        }

        activeOwner.current = session.ownerUserId
    }, [session.ownerUserId])

    useEffect(() => {
        if (recoveryRead.current) {
            return
        }

        recoveryRead.current = true
        const context = readRegistrationOperationContext()

        if (context === null) {
            return
        }

        if (context.ownerUserId !== session.ownerUserId) {
            clearParticipantOperationContext()
            return
        }

        if (context.eventId !== eventId && context.status === 'accepted') {
            return
        }

        if (initialMode === 'group' && context.status === 'accepted') {
            return
        }

        // oxlint-disable-next-line react/set-state-in-effect -- sessionStorage is only available after hydration.
        setRecoveryContext(context)

        if (context.eventId !== eventId) {
            setRecoveryMode('other-event')
            return
        }

        let recoveryModeValue: RecoveryMode = 'available'

        if (context.status === 'accepted') {
            recoveryModeValue = 'accepted'
        } else if (context.status === 'conflict') {
            recoveryModeValue = 'conflict'
        }

        setRecoveryMode(recoveryModeValue)

        if (context.status === 'pending' || context.status === 'conflict') {
            setOriginalOperation({ body: context.body, key: context.key })

            if (context.retryAfterUntil !== undefined && context.retryAfterUntil > Date.now()) {
                setCooldownNow(Date.now())
                setCooldownUntil(context.retryAfterUntil)
            }
        }
    }, [eventId, initialMode, session.ownerUserId])

    useEffect(() => {
        if (cooldownUntil === null) {
            return
        }

        const timer = globalThis.setInterval(() => {
            if (Date.now() >= cooldownUntil) {
                setCooldownUntil(null)
                setCooldownNow(null)
            } else {
                setCooldownNow(Date.now())
            }
        }, 250)

        return () => globalThis.clearInterval(timer)
    }, [cooldownUntil])

    const cooldownSeconds =
        cooldownUntil === null || cooldownNow === null
            ? 0
            : Math.max(0, Math.ceil((cooldownUntil - cooldownNow) / 1000))
    const retryBlocked =
        submission.status === 'error' &&
        submission.error.disposition === 'rate-limited' &&
        cooldownSeconds > 0
    const hasRetryError =
        submission.status === 'error' &&
        (submission.error.disposition === 'unknown' ||
            submission.error.disposition === 'rate-limited')
    const replayMatchesVisibleBody =
        originalOperation === null ||
        JSON.stringify(visibleBody) === JSON.stringify(originalOperation.body)
    const isLocked =
        submission.status === 'submitting' ||
        submission.status === 'storage-unavailable' ||
        recoveryMode === 'available' ||
        recoveryMode === 'accepted' ||
        recoveryMode === 'conflict' ||
        recoveryMode === 'other-event'

    function clearOperationState() {
        pendingOperation.current = null
        setOriginalOperation(null)
        setRecoveryContext(null)
        setRecoveryMode(null)
        setCooldownNow(null)
        setCooldownUntil(null)
    }

    // oxlint-disable-next-line sonarjs/cognitive-complexity
    async function performSubmission(body: RegistrationCreateRequest, key: string) {
        if (inFlight.current) {
            return
        }

        inFlight.current = true
        setSubmission({ status: 'submitting' })
        const requestLifetime = lifetime.current
        const requestOwner = session.ownerUserId
        const responseIsCurrent = () =>
            mounted.current &&
            lifetime.current === requestLifetime &&
            activeOwner.current === requestOwner

        try {
            const response = await session.runProtected(session.ownerUserId, async () => {
                try {
                    return await fetch('/api/participant/registrations', {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'Content-Type': 'application/json',
                            'Idempotency-Key': key,
                            'X-Participant-Owner-Id': session.ownerUserId,
                        },
                        body: JSON.stringify(body),
                    })
                } catch {
                    return new Response(null, { status: 503 })
                }
            })

            if (!responseIsCurrent()) {
                return
            }

            if (response === null) {
                setSubmission({ status: 'idle' })
                return
            }

            if (response.status !== 200 && response.status !== 201) {
                const error = await readRegistrationError(response, labels, body, locale)

                if (!responseIsCurrent()) {
                    return
                }

                if (error.fieldMessage !== undefined) {
                    for (const index of error.fieldEmailIndexes) {
                        onFieldError(index, error.fieldMessage)
                    }
                }

                if (error.disposition === 'definitive') {
                    if (
                        error.code === 'participant_owner_mismatch' ||
                        error.code === 'participant_owner_precondition_required'
                    ) {
                        clearOperationState()
                        clearParticipantOperationContext()
                        onRestoreForm(emptyRegistrationBody(eventId))
                        setSubmission({ status: 'owner-changed' })
                        return
                    }

                    if (error.code === 'idempotency_key_conflict') {
                        const conflictContext: RegistrationOperationContext = {
                            version: 1,
                            status: 'conflict',
                            ownerUserId: session.ownerUserId,
                            eventId: body.eventId,
                            key,
                            body,
                        }
                        saveRegistrationOperationContext(conflictContext)
                        setRecoveryContext(conflictContext)
                        setRecoveryMode('conflict')
                    } else {
                        clearOperationState()
                        clearParticipantOperationContext()
                    }
                }

                if (error.disposition !== 'rate-limited' || error.retryAfter === undefined) {
                    setCooldownNow(null)
                    setCooldownUntil(null)
                } else {
                    const now = Date.now()
                    const retryAfterUntil = now + error.retryAfter * 1000
                    setCooldownNow(now)
                    setCooldownUntil(retryAfterUntil)

                    saveRegistrationOperationContext({
                        version: 1,
                        status: 'pending',
                        ownerUserId: session.ownerUserId,
                        eventId: body.eventId,
                        key,
                        body,
                        retryAfterUntil,
                    })
                }

                setSubmission({
                    error,
                    status: 'error',
                })

                return
            }

            const result = await readRegistrationResponse(response)

            if (!responseIsCurrent()) {
                return
            }

            if (result === null || result.eventId !== body.eventId) {
                setSubmission({
                    error: unknownRegistrationError(labels),
                    status: 'error',
                })
                return
            }

            const storedAccepted = saveAcceptedRegistrationOperation(
                session.ownerUserId,
                body,
                key,
                result,
            )
            clearOperationState()
            setAcceptedStorageWarning(!storedAccepted)
            setSubmission({ status: 'success', response: result, httpStatus: response.status })
        } finally {
            inFlight.current = false
        }
    }

    async function prepareSubmission(body: RegistrationCreateRequest) {
        if (pendingOperation.current !== null || recoveryMode !== null) {
            return
        }

        const key = newRegistrationKey()
        const operation = { body, key }
        pendingOperation.current = operation
        setOriginalOperation(operation)
        const saved = saveRegistrationOperationContext({
            version: 1,
            status: 'pending',
            ownerUserId: session.ownerUserId,
            eventId: body.eventId,
            key,
            body,
        })

        if (!saved) {
            setSubmission({ status: 'storage-unavailable' })
            return
        }

        await performSubmission(body, key)
    }

    async function continueWithoutRecovery() {
        const operation = pendingOperation.current

        if (operation === null) {
            return
        }

        saveRegistrationOperationContext({
            version: 1,
            status: 'pending',
            ownerUserId: session.ownerUserId,
            eventId: operation.body.eventId,
            key: operation.key,
            body: operation.body,
        })
        await performSubmission(operation.body, operation.key)
    }

    async function retryPendingOperation() {
        const operation = pendingOperation.current

        if (operation === null || retryBlocked || !replayMatchesVisibleBody) {
            return
        }

        await performSubmission(operation.body, operation.key)
    }

    function recoverPendingOperation() {
        if (
            (recoveryContext?.status !== 'pending' && recoveryContext?.status !== 'conflict') ||
            recoveryContext.eventId !== eventId
        ) {
            return
        }

        pendingOperation.current = {
            body: recoveryContext.body,
            key: recoveryContext.key,
        }
        setOriginalOperation({
            body: recoveryContext.body,
            key: recoveryContext.key,
        })
        onRestoreForm(recoveryContext.body)
        setRecoveryMode(recoveryContext.status === 'conflict' ? 'conflict' : 'active')
        setSubmission({ status: 'idle' })
    }

    function restoreOriginalOperation() {
        if (originalOperation === null) {
            return
        }

        onRestoreForm(originalOperation.body)
    }

    function beginNewRegistration() {
        clearParticipantOperationContext()
        pendingOperation.current = null
        setOriginalOperation(null)
        setRecoveryContext(null)
        setRecoveryMode(null)
        setAcceptedStorageWarning(false)
        setSubmission({ status: 'idle' })
        onRestoreForm(emptyRegistrationBody(eventId))
    }

    return {
        acceptedStorageWarning,
        beginNewRegistration,
        captureSubmit: (): SubmitGuard => ({
            lifetime: lifetime.current,
            ownerUserId: session.ownerUserId,
        }),
        continueWithoutRecovery,
        cooldownSeconds,
        hasRetryError,
        hasUnresolvedOperation: originalOperation !== null,
        isLocked,
        isSubmitCurrent: (guard: SubmitGuard) =>
            mounted.current &&
            lifetime.current === guard.lifetime &&
            activeOwner.current === guard.ownerUserId,
        prepareSubmission,
        recoverPendingOperation,
        recoveryContext,
        recoveryMode,
        replayMatchesVisibleBody,
        restoreOriginalOperation,
        retryBlocked,
        retryPendingOperation,
        submission,
    }
}

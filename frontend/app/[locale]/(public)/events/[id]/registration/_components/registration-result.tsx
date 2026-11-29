'use client'

import type { RegistrationResponse } from '@repo/api'

import type { Messages } from '#/i18n/messages'
import type { RegistrationErrorInterpretation } from '@/[locale]/(public)/events/[id]/registration/_components/registration-errors'

import { Button } from '@repo/core/button'

export function RegistrationStorageUnavailable({
    labels,
    onContinue,
}: {
    labels: Messages['registration']
    onContinue: () => void
}) {
    return (
        <div role="alert" className="grid gap-3">
            <p>{labels.storageUnavailable}</p>
            <Button type="button" onClick={onContinue}>
                {labels.continueWithoutRecovery}
            </Button>
        </div>
    )
}

export function RegistrationFailure({
    cooldownSeconds,
    error,
    labels,
    onRestore,
    onRetry,
    replayMatchesVisibleBody,
    retryBlocked,
}: {
    cooldownSeconds: number
    error: RegistrationErrorInterpretation
    labels: Messages['registration']
    replayMatchesVisibleBody: boolean
    retryBlocked: boolean
    onRestore: () => void
    onRetry: () => void
}) {
    const retryable = error.disposition === 'unknown' || error.disposition === 'rate-limited'

    return (
        <div role="alert" className="grid gap-2">
            <p>{error.message}</p>
            {error.requestId !== undefined ? (
                <p>
                    {labels.requestReference}: <code>{error.requestId}</code>
                </p>
            ) : null}
            {error.disposition === 'rate-limited' &&
            error.retryAfter !== undefined &&
            cooldownSeconds > 0 ? (
                <p>{labels.retryAfter.replace('{seconds}', String(cooldownSeconds))}</p>
            ) : null}
            {retryable ? (
                <>
                    {!replayMatchesVisibleBody ? (
                        <Button type="button" variant="outline" onClick={onRestore}>
                            {labels.recoveryRestore}
                        </Button>
                    ) : null}
                    <Button
                        disabled={retryBlocked || !replayMatchesVisibleBody}
                        type="button"
                        onClick={onRetry}
                    >
                        {labels.retrySubmission}
                    </Button>
                </>
            ) : null}
        </div>
    )
}

export function RegistrationSuccess({
    httpStatus,
    labels,
    response,
}: {
    httpStatus: 200 | 201
    labels: Messages['registration']
    response: RegistrationResponse
}) {
    const isFree = response.holdExpiresAt === null && String(response.amountMinor) === '0'
    let message = labels.paidPending

    if (httpStatus === 200) {
        message = labels.replayNotice
    } else if (isFree) {
        message = labels.freeConfirmed
    }

    return (
        <section aria-label={labels.successTitle} className="grid gap-3" role="status">
            <h2 className="font-display text-xl">{labels.successTitle}</h2>
            <p>{message}</p>
            <p>
                {labels.groupId}: <code>{response.groupId}</code>
            </p>
            <ul className="grid gap-2">
                {response.seats.map((seat) => (
                    <li key={seat.registrationId}>
                        <span>{seat.participantName}</span> · {labels.seatId}:{' '}
                        <code>{seat.registrationId}</code> · {labels.seatStatus}:{' '}
                        {seat.status === 'confirmed' ? labels.confirmed : labels.pendingPayment}
                    </li>
                ))}
            </ul>
        </section>
    )
}

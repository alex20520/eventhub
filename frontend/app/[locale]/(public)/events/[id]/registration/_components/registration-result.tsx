'use client'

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

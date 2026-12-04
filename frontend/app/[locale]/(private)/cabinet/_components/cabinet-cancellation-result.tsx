import type { Locale } from '#/i18n/messages'
import type { useCabinetCancellation } from '@/[locale]/(private)/cabinet/_components/use-cabinet-cancellation'

import { Button } from '@repo/core/button'

import { getMessages } from '#/i18n/messages'
import { cancellationAnnouncement } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-announcement'
import { CabinetEvent } from '@/[locale]/(private)/cabinet/_components/cabinet-event'

function rejectionReason(code: string, reason: string | undefined, locale: Locale) {
    const labels = getMessages(locale).cabinet
    const cancelReasons: Record<string, string> = labels.actions.cancelReasons

    if (code === 'idempotency_key_conflict') {
        return labels.cancellationResult.keyConflict
    }

    return (
        cancelReasons[code] ??
        cancelReasons[reason ?? 'unavailable'] ??
        labels.cancellationResult.rejected
    )
}

export function CabinetCancellationResult({
    locale,
    operation,
}: {
    locale: Locale
    operation: ReturnType<typeof useCabinetCancellation>
}) {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationResult
    const statuses = getMessages(locale).status
    const { details, state } = operation

    if (state.status === 'idle') {
        return null
    }

    if (state.status === 'accepted') {
        return null
    }

    const denial =
        state.status === 'rejected' ? rejectionReason(state.code, state.reason, locale) : null

    return (
        <div className="grid min-w-0 gap-4">
            <p role="status" aria-label={text.announcement} aria-live="polite" aria-atomic="true">
                {cancellationAnnouncement(state.status, locale)}
            </p>
            {state.status === 'rejected' ? (
                <div role="alert" className="grid gap-2">
                    <p>{denial}</p>
                    {state.requestId !== undefined && state.requestId !== '' ? (
                        <p>
                            {text.requestId}: {state.requestId}
                        </p>
                    ) : null}
                </div>
            ) : null}
            {details === null || state.status === 'submitting' ? null : (
                <>
                    <p>
                        {statuses.place}:{' '}
                        {
                            {
                                confirmed: statuses.states.placeConfirmed,
                                pending_payment: statuses.states.bookingPending,
                                expired: statuses.states.bookingExpired,
                                cancelled: statuses.states.bookingCancelled,
                            }[details.status]
                        }
                    </p>
                    <CabinetEvent item={details} locale={locale} />
                </>
            )}
            {state.status === 'submitting' ? null : (
                <CancellationRecoveryActions operation={operation} locale={locale} />
            )}
        </div>
    )
}

function CancellationRecoveryActions({
    locale,
    operation,
}: {
    locale: Locale
    operation: ReturnType<typeof useCabinetCancellation>
}) {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationResult
    const { refreshStatus, retryAt, state, waiting } = operation
    const canRetry = state.status === 'unknown' || state.status === 'limited'
    const readDisabled = refreshStatus === 'pending' || waiting

    return (
        <>
            {retryAt !== null ? (
                <p role="status">
                    {text.retryAfter}{' '}
                    <time dateTime={new Date(retryAt).toISOString()}>
                        {new Date(retryAt).toLocaleString(locale)}
                    </time>
                </p>
            ) : null}
            {refreshStatus === 'pending' ? <p role="status">{text.refreshing}</p> : null}
            {refreshStatus === 'failed' ? <p role="alert">{text.refreshFailed}</p> : null}
            <Button
                type="button"
                variant="outline"
                className="min-w-0 whitespace-normal"
                disabled={readDisabled}
                onClick={() => {
                    void operation.refresh()
                }}
            >
                {labels.retryRead}
            </Button>
            {canRetry ? (
                <Button
                    type="button"
                    variant="destructive"
                    className="min-w-0 whitespace-normal"
                    disabled={readDisabled || operation.recoveryReadRequired}
                    onClick={() => {
                        void operation.retry()
                    }}
                >
                    {text.retryOperation}
                </Button>
            ) : null}
        </>
    )
}

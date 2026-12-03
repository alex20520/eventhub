import type { CancellationRefund, GroupPaymentStatusPayment } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'

function refundAmount(amountMinor: number | string, currency: string, locale: Locale) {
    const amount = BigInt(amountMinor) === 0n ? '0' : eventPrice({ amountMinor, currency }, locale)

    return `${amount} · ${currency}`
}

export function ResultRefundSummary({
    locale,
    payment,
}: {
    locale: Locale
    payment: GroupPaymentStatusPayment
}) {
    const text = getMessages(locale).paymentResult
    const pending =
        payment.reviewStatus === 'refund_pending' || BigInt(payment.pendingRefundAmountMinor) > 0n
    const completed = BigInt(payment.refundedAmountMinor) > 0n

    return (
        <>
            {pending ? (
                <section aria-label={text.refundPendingTotal} className="grid gap-2">
                    <h3>{text.refundPendingTotal}</h3>
                    <p>{text.refundPending}</p>
                    <p>
                        {refundAmount(payment.pendingRefundAmountMinor, payment.currency, locale)}
                    </p>
                </section>
            ) : null}
            {completed ? (
                <section aria-label={text.refundCompletedTotal} className="grid gap-2">
                    <h3>{text.refundCompletedTotal}</h3>
                    <p>{text.refundCompleted}</p>
                    <p>{refundAmount(payment.refundedAmountMinor, payment.currency, locale)}</p>
                </section>
            ) : null}
        </>
    )
}

export function ResultSeatRefunds({
    locale,
    refunds,
}: {
    locale: Locale
    refunds: CancellationRefund[] | null
}) {
    const labels = getMessages(locale)
    const text = labels.paymentResult

    if (refunds === null || refunds.length === 0) {
        return null
    }

    return (
        <section aria-label={text.refundOperations} className="grid gap-2">
            <h4>{text.refundOperations}</h4>
            <ul className="grid gap-4">
                {refunds.map((refund) => (
                    <li key={refund.refundId} className="grid gap-2">
                        <p>{labels.cabinet.cancellationResult.refundStatuses[refund.status]}</p>
                        <p>
                            {text.refundId}: <code>{refund.refundId}</code>
                        </p>
                        <p>
                            {text.paymentId}: <code>{refund.paymentId}</code>
                        </p>
                        <p>{refundAmount(refund.amountMinor, refund.currency, locale)}</p>
                        <p>{text.refundReasons[refund.reason]}</p>
                    </li>
                ))}
            </ul>
        </section>
    )
}

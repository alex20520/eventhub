import type { MyRegistrationGroupSeat } from '@repo/api'

import { Badge } from '@repo/core/badge'

import { getMessages, type Locale } from '#/i18n/messages'
import { isPaymentResultPending } from '#/modules/registration/financial-result'
import { financialStatusLabel } from '#/modules/registration/registration-status'

function paymentState(seat: MyRegistrationGroupSeat) {
    const payments = seat.payment ?? []
    if (
        seat.financial?.status === 'awaiting_reconciliation' ||
        payments.some((p) => p.reviewStatus === 'open')
    )
        return 'review'
    if (payments.some((p) => p.status === 'succeeded' && p.accountedAt != null)) return 'paid'
    const latest = payments.at(-1)
    if (latest && isPaymentResultPending(latest)) return 'processing'
    if (latest?.status === 'failed' || latest?.status === 'expired') return latest.status
    return seat.status === 'pending_payment' ? 'awaiting' : 'unknown'
}

function refundState(seat: MyRegistrationGroupSeat) {
    const state = seat.financial?.status
    if (state && state !== 'awaiting_reconciliation' && state !== 'not_required') return state
    switch (seat.refund?.at(-1)?.status) {
        case 'reserved':
        case 'uncertain':
            return 'refund_pending'
        case 'succeeded':
            return 'refunded'
        case 'failed':
            return 'refund_failed'
        default:
            return undefined
    }
}

export function CabinetFinancialBadges({
    seats,
    locale,
    awaitingShown = false,
}: {
    awaitingShown?: boolean
    seats: readonly MyRegistrationGroupSeat[]
    locale: Locale
}) {
    const labels = getMessages(locale)
    const text = labels.cabinet.place
    const states = labels.status.states
    const billable = seats.filter((seat) => BigInt(seat.amountMinor) > 0n)
    const active = billable.filter(
        (seat) => seat.status !== 'cancelled' && seat.status !== 'expired',
    )
    const payments = (active.length ? active : billable).map(paymentState)
    const payment =
        (
            ['review', 'processing', 'failed', 'expired', 'awaiting', 'unknown', 'paid'] as const
        ).find((state) => payments.includes(state)) ?? 'free'
    const badges = {
        review: [text.reconciliation, 'info'],
        processing: [states.bookingProcessing, 'info'],
        failed: [text.paymentFailed, 'destructive'],
        expired: [text.paymentExpired, 'warning'],
        awaiting: [states.bookingPending, 'warning'],
        unknown: [text.paymentUnknown, 'outline'],
        paid: [states.paymentPaid, 'success'],
        free: [text.paymentNotRequired, 'outline'],
    } as const
    const refunds = seats.map(refundState)
    const refund = (['refund_failed', 'refund_pending', 'refunded', 'no_refund'] as const).find(
        (state) =>
            state === 'no_refund'
                ? refunds.length > 0 && refunds.every((refund) => refund === 'no_refund')
                : refunds.includes(state),
    )
    const [label, variant] = badges[payment]
    return (
        <>
            {!(awaitingShown && payment === 'awaiting') && (
                <section aria-label={labels.status.payment}>
                    <Badge variant={variant}>{label}</Badge>
                </section>
            )}
            {refund && (
                <Badge variant={refund === 'refund_failed' ? 'destructive' : 'info'}>
                    {financialStatusLabel(refund, labels)}
                </Badge>
            )}
        </>
    )
}

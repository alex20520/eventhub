import type { GroupPaymentStatusResponse } from '@repo/api'

export function isPaymentResultPending(snapshot: GroupPaymentStatusResponse | null) {
    if (snapshot === null) {
        return false
    }

    const { payment } = snapshot

    if (payment === null) {
        return snapshot.seats.some((seat) => seat.effectiveStatus === 'pending_payment')
    }

    if (
        payment.reviewStatus === 'open' ||
        payment.reviewStatus === 'refund_pending' ||
        BigInt(payment.pendingRefundAmountMinor) > 0n
    ) {
        return true
    }

    if (
        payment.reviewStatus === 'resolved_refunded' ||
        payment.reviewStatus === 'resolved_by_decision'
    ) {
        return false
    }

    return (
        payment.accountedAt === null &&
        (payment.status === 'created' ||
            payment.status === 'uncertain' ||
            payment.status === 'pending' ||
            payment.status === 'succeeded' ||
            payment.signedSuccessReceivedAt !== null)
    )
}

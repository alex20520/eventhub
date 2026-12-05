import type { CancellationPayment, MyRegistrationItem } from '@repo/api'

export function isPaymentResultPending(payment: CancellationPayment) {
    return (
        payment.accountedAt === null &&
        (['created', 'pending', 'succeeded', 'uncertain'].includes(payment.status) ||
            payment.signedSuccessReceivedAt !== null)
    )
}

export function hasPendingFinancialResult(
    seats: readonly Pick<MyRegistrationItem, 'financial' | 'payment' | 'refund'>[],
) {
    return seats.some(
        (seat) =>
            seat.refund?.some(
                (refund) => refund.status === 'reserved' || refund.status === 'uncertain',
            ) ||
            seat.financial?.status === 'refund_pending' ||
            seat.financial?.status === 'awaiting_reconciliation' ||
            seat.payment?.some(
                (payment) =>
                    payment.reviewStatus === 'open' || payment.reviewStatus === 'refund_pending',
            ) === true,
    )
}

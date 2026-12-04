import type { GroupPaymentResponse } from '@repo/api'

import type { PaymentOperation } from '#/modules/registration/payment-operation'
import type { CheckoutSnapshot } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'

export function isCheckoutCancelled(snapshot: Pick<CheckoutSnapshot, 'seats'>) {
    return (
        snapshot.seats.length > 0 &&
        snapshot.seats.every((seat) => seat.effectiveStatus === 'cancelled')
    )
}

export function canStartCheckoutPayment(snapshot: CheckoutSnapshot) {
    return (
        snapshot.payAllowed &&
        !snapshot.awaitingReconciliation &&
        snapshot.holdExpiresAt !== null &&
        Date.parse(snapshot.holdExpiresAt) > Date.now() &&
        BigInt(snapshot.amountMinor) > 0n &&
        snapshot.seats.some((seat) => seat.effectiveStatus === 'pending_payment')
    )
}

export function checkoutPaymentRedirect(
    current: CheckoutSnapshot | null,
    attempt: GroupPaymentResponse,
    operation: PaymentOperation,
) {
    if (
        current === null ||
        current.groupId !== operation.groupId ||
        attempt.groupId !== operation.groupId
    ) {
        return null
    }

    const { offer } = current

    if (!canStartCheckoutPayment(current) || current.holdExpiresAt === null || offer === null) {
        return null
    }

    const offered =
        attempt.status === 'pending' &&
        Date.parse(current.holdExpiresAt) > Date.now() &&
        current.paymentVersion === operation.paymentVersion &&
        attempt.paymentVersion === current.paymentVersion &&
        attempt.currentPaymentVersion === current.paymentVersion &&
        attempt.holdExpiresAt === current.holdExpiresAt &&
        BigInt(attempt.amountMinor) === BigInt(current.amountMinor) &&
        attempt.currency === current.currency &&
        offer.paymentId === attempt.paymentId &&
        offer.redirectUrl === attempt.redirectUrl

    return offered ? offer.redirectUrl : null
}

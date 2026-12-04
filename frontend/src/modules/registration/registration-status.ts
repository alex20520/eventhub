import type { CancellationFinancial, MyRegistrationItem } from '@repo/api'

import type { Messages } from '#/i18n/messages'

export type RegistrationState = 'cancelled' | 'confirmed' | 'expired' | 'free' | 'pendingPayment'

export const seatStates: Record<MyRegistrationItem['status'], RegistrationState> = {
    pending_payment: 'pendingPayment',
    confirmed: 'confirmed',
    expired: 'expired',
    cancelled: 'cancelled',
}

export function financialStatusLabel(status: CancellationFinancial['status'], labels: Messages) {
    const text = labels.cabinet.place
    const statuses: Record<CancellationFinancial['status'], string> = {
        not_required: text.refundNotRequired,
        awaiting_reconciliation: text.reconciliation,
        no_refund: labels.status.states.paymentNoRefund,
        refund_pending: labels.status.states.paymentRefundPending,
        refunded: labels.status.states.paymentRefunded,
        refund_failed: text.refundFailed,
    }
    return statuses[status]
}

export type PaymentState =
    | 'awaiting'
    | 'noRefund'
    | 'paid'
    | 'processing'
    | 'refunded'
    | 'refundPending'

export interface BookingStatusDetails {
    cancelledAt?: string
    holdUntil?: string
    moneyResult?: string
}

export const registrationTones: Record<
    RegistrationState,
    'info' | 'outline' | 'success' | 'warning'
> = {
    cancelled: 'outline',
    confirmed: 'success',
    expired: 'warning',
    free: 'success',
    pendingPayment: 'warning',
}

export const paymentTones: Record<PaymentState, 'destructive' | 'info' | 'success' | 'warning'> = {
    awaiting: 'warning',
    noRefund: 'destructive',
    paid: 'success',
    processing: 'info',
    refundPending: 'info',
    refunded: 'success',
}

export function registrationLabel(
    state: RegistrationState,
    states: Messages['status']['states'],
): string {
    switch (state) {
        case 'cancelled': {
            return states.bookingCancelled
        }
        case 'confirmed': {
            return states.placeConfirmed
        }
        case 'expired': {
            return states.bookingExpired
        }
        case 'free': {
            return states.bookingFree
        }
        case 'pendingPayment': {
            return states.bookingPending
        }
    }
}

export function paymentLabel(state: PaymentState, states: Messages['status']['states']): string {
    switch (state) {
        case 'awaiting': {
            return states.bookingPending
        }
        case 'noRefund': {
            return states.paymentNoRefund
        }
        case 'paid': {
            return states.paymentPaid
        }
        case 'processing': {
            return states.bookingProcessing
        }
        case 'refundPending': {
            return states.paymentRefundPending
        }
        case 'refunded': {
            return states.paymentRefunded
        }
    }
}

export function registrationDetail(
    state: RegistrationState,
    labels: Messages['status']['details'],
    details?: BookingStatusDetails,
): string | undefined {
    switch (state) {
        case 'pendingPayment': {
            return details?.holdUntil === undefined
                ? undefined
                : labels.holdUntil.replace('{time}', details.holdUntil)
        }
        case 'expired': {
            return labels.expiredText
        }
        case 'cancelled': {
            return details?.cancelledAt === undefined || details.moneyResult === undefined
                ? undefined
                : labels.cancelledText
                      .replace('{date}', details.cancelledAt)
                      .replace('{moneyResult}', details.moneyResult)
        }
        case 'free': {
            return labels.freeText
        }
        default: {
            return undefined
        }
    }
}

export function paymentDetail(
    state: PaymentState | undefined,
    labels: Messages['status']['details'],
): string | undefined {
    switch (state) {
        case 'processing': {
            return labels.processingResult
        }
        case 'noRefund': {
            return labels.noRefundText
        }
        case 'refundPending': {
            return labels.refundPendingText
        }
        case 'refunded': {
            return labels.refundedText
        }
        default: {
            return undefined
        }
    }
}

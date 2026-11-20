import { Badge } from '@repo/core/badge'

import type { Locale, Messages } from '#/i18n/messages'
import { getMessages } from '#/i18n/messages'

export type RegistrationState =
    | 'cancelled'
    | 'confirmed'
    | 'expired'
    | 'free'
    | 'pendingPayment'

export type PaymentState =
    | 'awaiting'
    | 'noRefund'
    | 'paid'
    | 'processing'
    | 'refunded'
    | 'refundPending'

const registrationTones: Record<RegistrationState, 'info' | 'outline' | 'success' | 'warning'> = {
    cancelled: 'outline',
    confirmed: 'success',
    expired: 'warning',
    free: 'success',
    pendingPayment: 'warning',
}

const paymentTones: Record<PaymentState, 'destructive' | 'info' | 'success' | 'warning'> = {
    awaiting: 'warning',
    noRefund: 'destructive',
    paid: 'success',
    processing: 'info',
    refundPending: 'info',
    refunded: 'success',
}

function registrationLabel(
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

function paymentLabel(state: PaymentState, states: Messages['status']['states']): string {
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

export interface BookingStatusProps {
    details?: {
        cancelledAt?: string
        holdUntil?: string
        moneyResult?: string
    }
    locale?: Locale
    payment?: PaymentState
    registration: RegistrationState
}

export function BookingStatus({
    details,
    locale = 'ru',
    payment,
    registration,
}: BookingStatusProps) {
    const t = getMessages(locale).status
    const registrationDetail = (() => {
        switch (registration) {
            case 'pendingPayment': {
                return details?.holdUntil === undefined
                    ? undefined
                    : t.details.holdUntil.replace('{time}', details.holdUntil)
            }
            case 'expired': {
                return t.details.expiredText
            }
            case 'cancelled': {
                return details?.cancelledAt === undefined || details.moneyResult === undefined
                    ? undefined
                    : t.details.cancelledText
                            .replace('{date}', details.cancelledAt)
                            .replace('{moneyResult}', details.moneyResult)
            }
            case 'free': {
                return t.details.freeText
            }
            default: {
                return undefined
            }
        }
    })()

    const paymentDetail = (() => {
        switch (payment) {
            case 'processing': {
                return t.details.processingResult
            }
            case 'noRefund': {
                return t.details.noRefundText
            }
            case 'refundPending': {
                return t.details.refundPendingText
            }
            case 'refunded': {
                return t.details.refundedText
            }
            default: {
                return undefined
            }
        }
    })()

    return (
        <section
            aria-label={t.place}
            className={`
                w-[360px] max-w-full rounded-(--eventhub-radius-lg) border border-input bg-card
                p-[26px] text-sm shadow-sm
            `}
        >
            <h2 className="mb-4 font-display text-2xl">{t.place}</h2>
            <dl aria-live="polite" className="grid gap-4">
                <div className="grid gap-1.5">
                    <dt className="font-bold">{t.place}</dt>
                    <dd className="grid gap-1">
                        <Badge variant={registrationTones[registration]}>
                            {registrationLabel(registration, t.states)}
                        </Badge>
                        {registrationDetail !== undefined && (
                            <p className="text-xs text-muted-foreground">{registrationDetail}</p>
                        )}
                    </dd>
                </div>
                {payment && (
                    <div className="grid gap-1.5 border-t border-border pt-4">
                        <dt className="font-bold">{t.payment}</dt>
                        <dd className="grid gap-1">
                            <Badge variant={paymentTones[payment]}>
                                {paymentLabel(payment, t.states)}
                            </Badge>
                            {paymentDetail !== undefined && (
                                <p className="text-xs text-muted-foreground">{paymentDetail}</p>
                            )}
                        </dd>
                    </div>
                )}
            </dl>
        </section>
    )
}

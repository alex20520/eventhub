import type { Locale } from '#/i18n/messages'
import type {
    BookingStatusDetails,
    PaymentState,
    RegistrationState,
} from '#/modules/registration/registration-status'

import { Badge } from '@repo/core/badge'

import { getMessages } from '#/i18n/messages'
import {
    paymentDetail,
    paymentLabel,
    paymentTones,
    registrationDetail,
    registrationLabel,
    registrationTones,
} from '#/modules/registration/registration-status'

export interface BookingStatusProps {
    details?: BookingStatusDetails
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
    const registrationDescription = registrationDetail(registration, t.details, details)
    const paymentDescription = paymentDetail(payment, t.details)

    return (
        <section aria-label={t.place} className={`
            w-[360px] max-w-full rounded-lg border border-input bg-card p-[26px] text-sm shadow-sm
        `}>
            <h2 className="mb-4 font-display text-2xl">{t.place}</h2>
            <dl aria-live="polite" className="grid gap-4">
                <div className="grid gap-1.5">
                    <dt className="font-bold">{t.place}</dt>
                    <dd className="grid gap-1">
                        <Badge variant={registrationTones[registration]}>
                            {registrationLabel(registration, t.states)}
                        </Badge>
                        {registrationDescription !== undefined && (
                            <p className="text-xs text-muted-foreground">
                                {registrationDescription}
                            </p>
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
                            {paymentDescription !== undefined && (
                                <p className="text-xs text-muted-foreground">
                                    {paymentDescription}
                                </p>
                            )}
                        </dd>
                    </div>
                )}
            </dl>
        </section>
    )
}

import type { Locale } from '#/i18n/messages'
import type {
    BookingStatusDetails,
    PaymentState,
    RegistrationState,
} from '#/modules/registration/registration-status'

import { Badge } from '@repo/core/badge'
import { cn } from '@repo/core/cn'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import {
    paymentDetail,
    paymentLabel,
    paymentTones,
    registrationDetail,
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
        <section aria-label={t.place} className={cn(typographyPresetVariants({ preset: 'body' }), `
            w-[360px] max-w-full rounded-lg border border-input bg-card p-6 wrap-anywhere shadow-sm
        `)}>
            <TypographyPreset as="h2" preset="section-title" className="mb-4">
                {t.place}
            </TypographyPreset>
            <dl aria-live="polite" className="grid gap-4">
                <div className="grid gap-1.5">
                    <TypographyPreset as="dt" preset="label">
                        {t.place}
                    </TypographyPreset>
                    <dd className="grid gap-1">
                        <PlaceStatus state={registration} locale={locale} />
                        {registrationDescription !== undefined && (
                            <TypographyPreset
                                as="p"
                                preset="body"
                                className="text-muted-foreground"
                            >
                                {registrationDescription}
                            </TypographyPreset>
                        )}
                    </dd>
                </div>
                {payment && (
                    <div className="grid gap-1.5 border-t border-border pt-4">
                        <TypographyPreset as="dt" preset="label">
                            {t.payment}
                        </TypographyPreset>
                        <dd className="grid gap-1">
                            <Badge variant={paymentTones[payment]}>
                                {paymentLabel(payment, t.states)}
                            </Badge>
                            {paymentDescription !== undefined && (
                                <TypographyPreset
                                    as="p"
                                    preset="body"
                                    className="text-muted-foreground"
                                >
                                    {paymentDescription}
                                </TypographyPreset>
                            )}
                        </dd>
                    </div>
                )}
            </dl>
        </section>
    )
}

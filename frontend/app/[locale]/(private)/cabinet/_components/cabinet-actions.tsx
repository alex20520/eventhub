import type { RegistrationActions } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import { typographyPresetVariants } from '@repo/core/typography'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'

export function CabinetActions({
    actions,
    isGroupAuthor,
    locale,
    paymentOnly = false,
    showAmount = false,
}: {
    actions: RegistrationActions
    isGroupAuthor: boolean
    locale: Locale
    paymentOnly?: boolean
    showAmount?: boolean
}) {
    const messages = getMessages(locale)
    const labels = messages.cabinet.actions
    const pay = isGroupAuthor ? actions.pay : null
    const paymentLabel = isGroupAuthor
        ? (labels.payReasons[pay?.reason ?? 'unavailable'] ?? labels.payReasons.unavailable)
        : labels.payerOnly

    const cancellationLabel = actions.cancel.allowed
        ? null
        : (labels.cancelReasons[actions.cancel.reason ?? 'unavailable'] ??
          labels.cancelReasons.unavailable)

    return (
        <section
            aria-label={labels.title}
            className={typographyPresetVariants({
                preset: 'body',
                className: 'grid gap-2 text-muted-foreground',
            })}
        >
            {pay?.allowed ? (
                <Link
                    href={localizedPath(
                        `/event-registrations/${encodeURIComponent(pay.groupId)}/checkout`,
                        locale,
                    )}
                    prefetch={false}
                    className={buttonVariants({
                        className: 'justify-self-start whitespace-normal',
                    })}
                >
                    {messages.checkout.pay}
                    {showAmount ? ` · ${eventPrice(pay, locale)}` : ''}
                </Link>
            ) : (
                <p>{paymentLabel}</p>
            )}
            {!paymentOnly && cancellationLabel !== null && <p>{cancellationLabel}</p>}
        </section>
    )
}

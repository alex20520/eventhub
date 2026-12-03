import type { RegistrationActions } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

export function CabinetActions({
    actions,
    isGroupAuthor,
    locale,
}: {
    actions: RegistrationActions
    isGroupAuthor: boolean
    locale: Locale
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
        <section aria-label={labels.title} className="grid gap-2 text-sm text-muted-foreground">
            {pay?.allowed ? (
                <Link
                    href={localizedPath(
                        `/registration-groups/${encodeURIComponent(pay.groupId)}/checkout`,
                        locale,
                    )}
                    prefetch={false}
                    className={buttonVariants({
                        className: 'justify-self-start whitespace-normal',
                    })}
                >
                    {messages.checkout.pay}
                </Link>
            ) : (
                <p>{paymentLabel}</p>
            )}
            {cancellationLabel === null ? null : <p>{cancellationLabel}</p>}
        </section>
    )
}

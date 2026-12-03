import type { RegistrationActions } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'

export function CabinetActions({
    actions,
    isGroupAuthor,
    locale,
}: {
    actions: RegistrationActions
    isGroupAuthor: boolean
    locale: Locale
}) {
    const labels = getMessages(locale).cabinet.actions
    const pay = isGroupAuthor ? actions.pay : null
    let paymentLabel: string = isGroupAuthor ? labels.payReasons.unavailable : labels.payerOnly

    if (pay !== null) {
        paymentLabel = pay.allowed
            ? labels.checkoutUnavailable
            : (labels.payReasons[pay.reason ?? 'unavailable'] ?? labels.payReasons.unavailable)
    }

    const cancellationLabel = actions.cancel.allowed
        ? null
        : (labels.cancelReasons[actions.cancel.reason ?? 'unavailable'] ??
          labels.cancelReasons.unavailable)

    return (
        <section aria-label={labels.title} className="grid gap-2 text-sm text-muted-foreground">
            <p>{paymentLabel}</p>
            {cancellationLabel === null ? null : <p>{cancellationLabel}</p>}
        </section>
    )
}

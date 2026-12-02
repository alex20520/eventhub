import type { RegistrationCancellation } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { formatDateTime } from '#/utils/date'

export function CabinetCancellationSnapshot({
    cancellation,
    locale,
}: {
    cancellation: RegistrationCancellation
    locale: Locale
}) {
    const text = getMessages(locale).cabinet.cancellationSnapshot
    const dates = [
        { label: text.cancelledAt, value: cancellation.cancelledAt },
        { label: text.eventStart, value: cancellation.startsAtAtCancellation },
    ]

    return (
        <section aria-label={text.title} className="grid gap-3 text-sm">
            <h4 className="font-semibold">{text.title}</h4>
            <dl className="grid gap-3">
                {dates.map(({ label, value }) => (
                    <div key={label} className="grid gap-1">
                        <dt className="text-muted-foreground">{label}</dt>
                        <dd>
                            <time dateTime={value}>
                                {formatDateTime(new Date(value), locale, 'UTC')}
                            </time>
                            {' · UTC'}
                        </dd>
                    </div>
                ))}
                <div className="grid gap-1">
                    <dt className="text-muted-foreground">{text.window}</dt>
                    <dd>{text.windows[cancellation.refundWindow]}</dd>
                </div>
            </dl>
            <p className="text-muted-foreground">{text.explanation}</p>
        </section>
    )
}

import type { MyRegistrationEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'

export function CabinetReschedule({
    event,
    locale,
}: {
    event: MyRegistrationEvent
    locale: Locale
}) {
    const move = event.lastReschedule

    if (move === null) {
        return null
    }

    const text = getMessages(locale).cabinet.reschedule

    return (
        <section aria-label={text.title} className={`
            grid min-w-0 gap-3 rounded-lg border border-primary/30 bg-primary/5 p-4 text-sm
            wrap-anywhere
        `}>
            <h3 className="font-semibold">{text.title}</h3>
            <dl className="grid gap-3">
                <RescheduleDate
                    label={text.previous}
                    value={move.oldStartsAt}
                    timezone={move.oldTimezone}
                    locale={locale}
                />
                <RescheduleDate
                    label={text.next}
                    value={move.newStartsAt}
                    timezone={move.newTimezone}
                    locale={locale}
                />
            </dl>
            <p className="text-muted-foreground">{text.conditions}</p>
        </section>
    )
}

function RescheduleDate({
    label,
    locale,
    timezone,
    value,
}: {
    label: string
    locale: Locale
    timezone: string
    value: string
}) {
    const date = new Date(value)

    return (
        <div className="grid gap-1">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>
                <time dateTime={value}>{formatDateTime(date, locale, timezone)}</time>
                {' · '}
                {timezone}
                {' · '}
                {formatTimezoneLabel(timezone, date, locale)}
            </dd>
        </div>
    )
}

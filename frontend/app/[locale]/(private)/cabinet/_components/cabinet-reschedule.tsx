import type { MyRegistrationEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'
import { CalendarDaysIcon } from 'lucide-react'

import { Notice } from '#/components/eventhub/notice'
import { getMessages } from '#/i18n/messages'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'

export function CabinetReschedule({
    event,
    locale,
    summary = false,
}: {
    event: MyRegistrationEvent
    locale: Locale
    summary?: boolean
}) {
    const move = event.lastReschedule

    if (move === null) {
        return null
    }

    const text = getMessages(locale).cabinet.reschedule

    if (summary) {
        const labels = getMessages(locale).cabinet.list
        const date = new Date(move.newStartsAt)
        return (
            <section aria-label={text.title}>
                <Notice variant="warning" icon={CalendarDaysIcon} title={labels.rescheduledTitle}>
                    <p>
                        {event.title} · {labels.newStart}:{' '}
                        <time dateTime={move.newStartsAt}>
                            {formatDateTime(date, locale, move.newTimezone)}
                        </time>{' '}
                        · {formatTimezoneLabel(move.newTimezone, date, locale)}.{' '}
                        {labels.rescheduledConditions}
                    </p>
                </Notice>
            </section>
        )
    }

    return (
        <section
            aria-label={text.title}
            className={typographyPresetVariants({
                preset: 'body',
                className:
                    'grid min-w-0 gap-3 rounded-lg border border-primary/30 bg-primary/5 p-4 wrap-anywhere',
            })}
        >
            <h3 className={typographyPresetVariants({ preset: 'label' })}>{text.title}</h3>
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
            <TypographyPreset as="dt" preset="label" className="text-muted-foreground">
                {label}
            </TypographyPreset>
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

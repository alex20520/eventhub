import type { ProgrammeItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { formatDate } from '#/utils/date'

export function EventProgramme({
    items,
    locale,
    startsAt,
    timezone,
}: {
    items: ProgrammeItem[]
    locale: Locale
    startsAt: string
    timezone: string
}) {
    const date = new Intl.DateTimeFormat('en-CA', { timeZone: timezone, dateStyle: 'short' })
    const startDay = date.format(new Date(startsAt))
    const clock = new Intl.DateTimeFormat(locale, {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZone: timezone,
    })

    return (
        <div className="border-t border-input font-sans text-foreground">
            <ol>
                {items.map(({ description, id, startsAt: itemStart, title }) => (
                    <li key={id} className={`
                        grid grid-cols-[64px_minmax(0,1fr)] gap-3 border-b border-border py-4.5
                        md:grid-cols-[88px_minmax(0,1fr)] md:gap-5
                    `}>
                        <time className={`
                            pt-0.5 font-mono text-sm leading-[1.6] font-bold text-primary-hover
                        `} dateTime={itemStart}>
                            {clock.format(new Date(itemStart))}
                            {date.format(new Date(itemStart)) !== startDay ? (
                                <span className="mt-1 block text-xs font-normal wrap-anywhere">
                                    {formatDate(new Date(itemStart), locale, timezone)}
                                </span>
                            ) : null}
                        </time>
                        <div className="min-w-0 wrap-anywhere">
                            <strong className={`
                                mb-1 block text-base leading-[1.6] font-bold whitespace-pre-wrap
                            `}>{title}</strong>
                            {description !== null && description !== '' ? <p className={`
                                text-sm leading-[1.6] font-normal whitespace-pre-wrap
                                text-muted-foreground
                            `}>{description}</p> : null}
                        </div>
                    </li>
                ))}
            </ol>
        </div>
    )
}

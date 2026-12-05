import type { ProgrammeItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'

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
        <TypographyPreset as="div" preset="body" className="border-t border-input text-foreground">
            <ol>
                {items.map(({ description, id, startsAt: itemStart, title }) => (
                    <li key={id} className={`
                        grid grid-cols-[64px_minmax(0,1fr)] gap-3 border-b border-border py-4
                        md:grid-cols-[88px_minmax(0,1fr)] md:gap-5
                    `}>
                        <time
                            className={cn(
                                typographyPresetVariants({ preset: 'label' }),
                                typographyPresetVariants({ preset: 'technical-value' }),
                                'pt-0.5 text-primary-hover',
                            )}
                            dateTime={itemStart}
                        >
                            {clock.format(new Date(itemStart))}
                            {date.format(new Date(itemStart)) !== startDay ? (
                                <TypographyPreset
                                    as="span"
                                    preset="body"
                                    className="mt-1 block wrap-anywhere"
                                >
                                    {formatDate(new Date(itemStart), locale, timezone)}
                                </TypographyPreset>
                            ) : null}
                        </time>
                        <div className="min-w-0 wrap-anywhere">
                            <TypographyPreset as="strong" preset="label" className={`
                                mb-1 block whitespace-pre-wrap
                            `}>
                                {title}
                            </TypographyPreset>
                            {description !== null && description !== '' ? (
                                <TypographyPreset as="p" preset="body" className={`
                                whitespace-pre-wrap text-muted-foreground
                            `}>
                                    {description}
                                </TypographyPreset>
                            ) : null}
                        </div>
                    </li>
                ))}
            </ol>
        </TypographyPreset>
    )
}

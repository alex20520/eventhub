import type { EventCatalogItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { CalendarDaysIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'
import { formatTimezoneLabel } from '#/utils/timezone'

const posterColors = [
    'bg-(--poster-orange)',
    'bg-(--poster-blue)',
    'bg-(--poster-lime)',
    'bg-(--poster-pink)',
]

export function EventCard({
    event,
    index,
    locale,
}: {
    event: EventCatalogItem
    index: number
    locale: Locale
}) {
    const labels = getMessages(locale).booking
    const start = new Date(event.startsAt)
    const seats = event.availability.availableSeats
    const seatsTone = seats === 0 ? 'text-destructive' : 'text-success'
    const hasLowSeats = seats > 0 && seats <= 8
    return (
        <article className={`
            relative flex h-full min-w-0 flex-col overflow-hidden rounded-lg border border-border
            bg-card transition-[transform,box-shadow,border-color] duration-180
            hover:-translate-y-1 hover:border-input hover:shadow-sm
            motion-reduce:transform-none
        `}>
            <Link
                aria-label={event.title}
                href={localizedPath(`/events/${encodeURIComponent(event.sourceId)}`, locale)}
                className="absolute inset-0 z-3 rounded-[inherit]"
            />
            <div aria-hidden="true" data-pattern={['ring', 'lines', 'dot'][index % 3]} className={`
                relative h-33 overflow-hidden text-(--eventhub-hero-surface)
                before:absolute before:-top-18 before:-right-6 before:size-45 before:rounded-full
                before:border-28 before:border-current before:opacity-90 before:content-['']
                after:absolute after:bottom-[-72px] after:left-7 after:size-27.5 after:rotate-45
                after:border-20 after:border-current after:opacity-80 after:content-['']
                data-[pattern=dot]:before:top-5.5 data-[pattern=dot]:before:right-7
                data-[pattern=dot]:before:size-29.5 data-[pattern=dot]:before:border-0
                data-[pattern=dot]:before:bg-current
                data-[pattern=dot]:after:bottom-5.5 data-[pattern=dot]:after:left-9.5
                data-[pattern=dot]:after:size-17 data-[pattern=dot]:after:rotate-0
                data-[pattern=dot]:after:rounded-full data-[pattern=dot]:after:border-12
                data-[pattern=lines]:before:top-9 data-[pattern=lines]:before:-right-5
                data-[pattern=lines]:before:h-20 data-[pattern=lines]:before:w-55
                data-[pattern=lines]:before:-rotate-18 data-[pattern=lines]:before:rounded-none
                data-[pattern=lines]:before:border-0 data-[pattern=lines]:before:border-y-18
                md:h-42.5
                ${posterColors[index % posterColors.length] ?? 'bg-(--poster-orange)'}
            `}>
                <span className={`
                    absolute top-4.5 left-5 z-1 text-[11px] font-extrabold tracking-[.14em]
                `}>EVENT / {String(index + 1).padStart(2, '0')}</span>
            </div>
            <div className={`
                flex flex-1 flex-col p-4.5
                md:p-5
            `}>
                <div className="mb-3 flex items-start gap-2 text-xs font-bold text-muted-foreground">
                    <CalendarDaysIcon aria-hidden="true" className="size-3.5 shrink-0" />
                    <span>
                        <time dateTime={event.startsAt}>
                            {new Intl.DateTimeFormat(locale, {
                                dateStyle: 'long',
                                timeStyle: 'short',
                                timeZone: event.timezone,
                            }).format(start)}
                        </time>
                        {' · '}
                        {formatTimezoneLabel(event.timezone, start, locale)}
                    </span>
                </div>
                <h2 className={`
                    mb-2.5 font-display text-[21px] leading-[1.28] tracking-tight wrap-anywhere
                    md:text-xl
                `}>{event.title}</h2>
                <p className="mb-4.5 line-clamp-3 text-xs whitespace-pre-wrap text-muted-foreground">
                    {event.description}
                </p>
                <div className={`
                    mt-auto flex flex-wrap items-end justify-between gap-3 border-t border-dashed
                    border-input pt-4
                `}>
                    <span className="text-base font-extrabold tracking-tight wrap-anywhere">
                        {eventPrice(event, locale)}
                    </span>
                    <span
                        className={cn(
                            'text-right text-xs font-bold',
                            hasLowSeats ? 'text-warning' : seatsTone,
                        )}
                    >
                        {seats === 0
                            ? labels.seatsOut
                            : `${new Intl.NumberFormat(locale).format(seats)} ${labels.seatsLeft}`}
                    </span>
                </div>
            </div>
        </article>
    )
}

import type { EventCatalogItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { cn } from '@repo/core/cn'
import { CalendarDaysIcon, MapPinIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { EventArtwork } from '#/modules/events/artwork'
import { eventPrice } from '#/modules/events/price'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'

export function EventCard({ event, locale }: { event: EventCatalogItem; locale: Locale }) {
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
            <div aria-hidden="true" className={`
                relative h-33 overflow-hidden text-(--eventhub-hero-surface)
                md:h-42.5
            `}>
                <EventArtwork sourceId={event.sourceId} />
            </div>
            <div className={`
                flex flex-1 flex-col p-4.5
                md:p-5
            `}>
                <div className="mb-3 flex items-start gap-2 text-xs font-bold text-muted-foreground">
                    <CalendarDaysIcon aria-hidden="true" className="size-3.5 shrink-0" />
                    <span>
                        <time dateTime={event.startsAt}>
                            {formatDateTime(start, locale, event.timezone)}
                        </time>
                        {' · '}
                        {formatTimezoneLabel(event.timezone, start, locale)}
                    </span>
                </div>
                <h2 className={`
                    mb-2.5 font-display text-[21px] leading-[1.28] tracking-tight wrap-anywhere
                    md:text-xl
                `}>{event.title}</h2>
                {event.city || event.topic ? (
                    <p className={`
                        mb-4.5 flex items-start gap-1.75 text-xs wrap-anywhere text-muted-foreground
                    `} data-event-classification="">
                        <MapPinIcon aria-hidden="true" className="size-4 shrink-0" />
                        <span className="min-w-0">
                            {[event.city?.name, event.topic?.name]
                                .filter((name) => name !== undefined)
                                .join(' · ')}
                        </span>
                    </p>
                ) : null}
                <p className={`
                    mb-4.5 line-clamp-3 text-xs whitespace-pre-wrap text-muted-foreground
                `} data-event-card-description="">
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

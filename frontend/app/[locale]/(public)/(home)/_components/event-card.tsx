import type { EventCatalogItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Card, CardContent, CardFooter } from '@repo/core/card'
import { cn } from '@repo/core/cn'
import { TypographyPreset } from '@repo/core/typography'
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
        <article className="h-full min-w-0">
            <Card size="sm" className={`
                relative h-full transition-[scale,box-shadow,border-color] duration-200 ease-out
                hover:border-input hover:shadow-sm
                data-[size=sm]:pt-0
                motion-safe:hover:scale-[1.015]
                motion-reduce:transition-none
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
                <CardContent className="flex flex-1 flex-col">
                    <TypographyPreset
                        as="div"
                        preset="label"
                        className="flex items-center gap-2 text-muted-foreground"
                    >
                        <CalendarDaysIcon aria-hidden="true" className="size-3.5 shrink-0" />
                        <span>
                            <time dateTime={event.startsAt}>
                                {formatDateTime(start, locale, event.timezone)}
                            </time>
                            {' · '}
                            {formatTimezoneLabel(event.timezone, start, locale)}
                        </span>
                    </TypographyPreset>
                    <TypographyPreset as="h2" preset="section-title" className="wrap-anywhere">
                        {event.title}
                    </TypographyPreset>
                    {event.city || event.topic ? (
                        <TypographyPreset as="p" preset="body" className={`
                        flex items-center gap-2 wrap-anywhere text-muted-foreground
                    `} data-event-classification="">
                            <MapPinIcon aria-hidden="true" className="size-4 shrink-0" />
                            <span className="min-w-0">
                                {[event.city?.name, event.topic?.name]
                                    .filter((name) => name !== undefined)
                                    .join(' · ')}
                            </span>
                        </TypographyPreset>
                    ) : null}
                    <TypographyPreset as="p" preset="body" className={`
                        line-clamp-3 wrap-anywhere whitespace-pre-wrap text-muted-foreground
                    `} data-event-card-description="">
                        {event.description}
                    </TypographyPreset>
                </CardContent>
                <CardFooter className={`
                    mt-auto flex-wrap items-end justify-between gap-3 border-t border-dashed
                    border-input
                `}>
                    <TypographyPreset as="span" preset="label" className="wrap-anywhere">
                        {eventPrice(event, locale)}
                    </TypographyPreset>
                    <TypographyPreset
                        as="span"
                        preset="label"
                        className={cn(
                            'text-right wrap-anywhere',
                            hasLowSeats ? 'text-warning' : seatsTone,
                        )}
                    >
                        {seats === 0
                            ? labels.seatsOut
                            : `${new Intl.NumberFormat(locale).format(seats)} ${labels.seatsLeft}`}
                    </TypographyPreset>
                </CardFooter>
            </Card>
        </article>
    )
}

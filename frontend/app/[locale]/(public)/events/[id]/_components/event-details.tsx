import type { CSSProperties } from 'react'

import type { Locale } from '#/i18n/messages'
import type { EventView } from '@/[locale]/(public)/events/[id]/event-response'

import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@repo/core/breadcrumb'
import { CalendarDaysIcon, ClockIcon, MapPinIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { EventArtwork } from '#/modules/events/artwork'
import { eventArtworkVariant } from '#/modules/events/artwork-variant'
import { formatEventInterval } from '#/modules/events/interval'
import { eventPrice } from '#/modules/events/price'
import { navigation } from '#/navigation/routes'
import { formatDateTime, getCalendarDateParts } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { EventBooking } from '@/[locale]/(public)/events/[id]/_components/event-booking'
import {
    eventFactsGridClassName,
    eventHeroClassName,
    eventHeroGridClassName,
} from '@/[locale]/(public)/events/[id]/_components/event-layout'
import { EventProgramme } from '@/[locale]/(public)/events/[id]/_components/event-programme'
import { bookingAvailability } from '@/[locale]/(public)/events/[id]/event-booking'

export interface EventDetailsProps extends EventView {
    locale: Locale
    unpublished?: boolean
}

function EventClassification({ city, topic }: Pick<EventView, 'city' | 'topic'>) {
    if (!city && !topic) {
        return null
    }

    return (
        <div className="mb-4 flex flex-wrap gap-3" data-event-classification="">
            {(
                [
                    ['topic', topic],
                    ['city', city],
                ] as const
            ).map(([key, item]) =>
                item === null ? null : (
                    <span key={key} className={`
                        inline-flex min-h-6.5 w-fit max-w-full items-center rounded-full border
                        border-transparent bg-[#20211d] px-2.25 py-1 text-2xs leading-[1.35]
                        font-extrabold wrap-anywhere text-[#fffdf8]
                    `}>
                        {item.name}
                    </span>
                ),
            )}
        </div>
    )
}

export function EventDetails({ locale, unpublished = false, ...event }: EventDetailsProps) {
    const speakers = event.speakers ?? []
    const labels = getMessages(locale)
    const start = new Date(event.startsAt)
    const dateParts = getCalendarDateParts(start, locale, event.timezone)
    const interval = formatEventInterval(event.startsAt, event.endsAt, event.timezone, locale)
    const registrationOpensAt =
        event.registrationOpensAt === null ? null : new Date(event.registrationOpensAt)
    const state = bookingAvailability(event.availability, BigInt(event.amountMinor) === 0n)
    const priceLabel = eventPrice(event, locale)
    const closedDescription =
        event.availability.reason === 'capacity_conflict'
            ? labels.booking.registrationClosedText
            : labels.booking.closedText
    const booking = {
        registrationHref: localizedPath(
            `/events/${encodeURIComponent(event.sourceId)}/registration`,
            locale,
        ),
        availability: state,
        available: event.availability.availableSeats,
        capacity: event.capacity,
        closedDescription: state === 'soldOut' ? labels.booking.soldOutText : closedDescription,
        locale,
        opensAtLabel:
            registrationOpensAt === null
                ? undefined
                : `${formatDateTime(registrationOpensAt, locale, event.timezone)} · ${formatTimezoneLabel(event.timezone, registrationOpensAt, locale)}`,
        priceLabel,
    }
    return (
        <article className={`
            pb-36
            md:pb-0
        `}>
            <Breadcrumb aria-label={labels.event.breadcrumb} className="mb-6">
                <BreadcrumbList className="items-start gap-2 text-xs">
                    <BreadcrumbItem>
                        <BreadcrumbLink
                            className="hover:underline"
                            render={<Link href={localizedPath(navigation.catalog.href, locale)} />}
                        >
                            {labels.shell.catalog}
                        </BreadcrumbLink>
                    </BreadcrumbItem>
                    <BreadcrumbSeparator />
                    <BreadcrumbItem className="min-w-0">
                        <BreadcrumbPage className="wrap-anywhere">{event.title}</BreadcrumbPage>
                    </BreadcrumbItem>
                </BreadcrumbList>
            </Breadcrumb>
            <header
                className={eventHeroClassName}
                style={
                    {
                        '--event-artwork-color': eventArtworkVariant(event.sourceId).color,
                    } as CSSProperties
                }
            >
                <EventArtwork sourceId={event.sourceId} />
                <div aria-hidden="true" className={`
                    pointer-events-none absolute inset-y-0 left-0 w-[calc(100%-22px)]
                    bg-(--event-artwork-color)
                    md:w-[calc(100%-220px)]
                    [@media(width>900px)]:w-[calc(100%-232px)]
                `} />
                <div className={eventHeroGridClassName}>
                    <div className="flex min-w-0 flex-col">
                        <EventClassification city={event.city} topic={event.topic} />
                        <h1 className={`
                            mb-4 max-w-212.5 font-display text-hero-mobile leading-[1.13]
                            font-normal tracking-(--eventhub-tracking-hero) wrap-anywhere
                            md:text-hero
                        `}>{event.title}</h1>
                        {event.description !== '' ? (
                            <p className={`
                                mb-7 max-w-175 text-base leading-[1.6] font-normal wrap-anywhere
                                whitespace-pre-wrap
                                md:text-lg
                            `} data-event-lead="">
                                {event.description}
                            </p>
                        ) : null}
                        <div
                            className="mt-auto flex flex-wrap gap-x-6 gap-y-3 pt-3 text-sm"
                            data-event-metadata=""
                        >
                            <p className="flex items-start gap-2">
                                <CalendarDaysIcon
                                    aria-hidden="true"
                                    className="mt-0.5 size-4.5 shrink-0"
                                />
                                <time dateTime={event.startsAt}>
                                    {new Intl.DateTimeFormat(locale, {
                                        dateStyle: 'long',
                                        timeZone: event.timezone,
                                    }).format(start)}
                                </time>
                            </p>
                            <p className="flex items-start gap-2">
                                <ClockIcon
                                    aria-hidden="true"
                                    className="mt-0.5 size-4.5 shrink-0"
                                />
                                <span className="min-w-0 wrap-anywhere">
                                    <span data-event-interval="">{interval.range}</span>
                                    {interval.duration === null ? null : (
                                        <>
                                            {' '}
                                            ·{' '}
                                            <span data-event-duration="">{interval.duration}</span>
                                        </>
                                    )}
                                    {' · '}
                                    {formatTimezoneLabel(event.timezone, start, locale)}
                                </span>
                            </p>
                            {event.venue ? (
                                <p className="flex items-start gap-2 wrap-anywhere">
                                    <MapPinIcon
                                        aria-hidden="true"
                                        className="mt-0.5 size-4.5 shrink-0"
                                    />
                                    {event.venue.name}
                                </p>
                            ) : null}
                        </div>
                    </div>
                    <div aria-hidden="true" className={`
                        hidden self-start rounded-md border border-current/30
                        bg-(--event-artwork-color) px-3 py-5 text-center
                        md:grid
                    `}>
                        <span className="font-display text-hero leading-none">{dateParts.day}</span>
                        <span className="mt-2 text-xs font-extrabold tracking-[.12em] uppercase">
                            {dateParts.month}
                        </span>
                        <span className="mt-2 text-xs font-extrabold tracking-[.12em] uppercase">
                            {dateParts.year}
                        </span>
                    </div>
                </div>
            </header>
            <div className={eventFactsGridClassName}>
                <div className={`
                    min-w-0 space-y-8.5
                    md:space-y-11
                `}>
                    {event.body !== '' ? (
                        <section aria-labelledby="event-about">
                            <h2 className={`
                                mb-4.5 font-display text-section-mobile
                                md:text-2xl
                            `} id="event-about">
                                {labels.event.about}
                            </h2>
                            <p className={`
                                max-w-prose wrap-anywhere whitespace-pre-wrap text-muted-foreground
                            `}>{event.body}</p>
                        </section>
                    ) : null}
                    {(event.programmeItems?.length ?? 0) > 0 ? (
                        <section aria-labelledby="event-programme">
                            <h2 className={`
                                mb-4.5 font-display text-section-mobile leading-[1.3] font-normal
                                md:text-2xl
                            `} id="event-programme">
                                {labels.event.programme}
                            </h2>
                            <EventProgramme
                                items={event.programmeItems ?? []}
                                locale={locale}
                                startsAt={event.startsAt}
                                timezone={event.timezone}
                            />
                        </section>
                    ) : null}
                    {speakers.length > 0 ? (
                        <section aria-labelledby="event-speakers">
                            <h2 className={`
                                mb-4.5 font-display text-section-mobile
                                md:text-2xl
                            `} id="event-speakers">
                                {labels.event.speakers}
                            </h2>
                            <ul className={`
                                grid gap-4
                                md:grid-cols-2
                            `}>
                                {speakers.map((speaker) => (
                                    <li key={`${speaker.sourceId}:${speaker.position}`} className={`
                                        flex min-w-0 items-center gap-3.5 rounded-md border
                                        border-border bg-card p-4
                                    `}>
                                        <span aria-hidden="true" className={`
                                            grid size-13 shrink-0 place-items-center
                                            rounded-[50%_50%_50%_12px] bg-(--poster-blue)
                                            font-display text-(--eventhub-hero-surface)
                                        `}>
                                            {speaker.name
                                                .split(/\s+/)
                                                .slice(0, 2)
                                                .map((part) => part[0])
                                                .join('')}
                                        </span>
                                        <div className="min-w-0 wrap-anywhere">
                                            <h3 className="text-sm font-bold">{speaker.name}</h3>
                                            {speaker.bio !== null && speaker.bio !== '' ? (
                                                <p className={`
                                                    mt-1 text-xs whitespace-pre-wrap
                                                    text-muted-foreground
                                                `}>{speaker.bio}</p>
                                            ) : null}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}
                    {event.venue ? (
                        <section aria-labelledby="event-venue">
                            <h2 className={`
                                mb-4.5 font-display text-section-mobile
                                md:text-2xl
                            `} id="event-venue">
                                {labels.event.venue}
                            </h2>
                            <div className="rounded-md bg-muted p-5.5 wrap-anywhere">
                                <h3 className="mb-1.5 font-bold">{event.venue.name}</h3>
                                {event.venue.address !== null && event.venue.address !== '' ? (
                                    <p className="text-sm text-muted-foreground">
                                        {event.venue.address}
                                    </p>
                                ) : null}
                            </div>
                        </section>
                    ) : null}
                </div>
                {unpublished ? null : <EventBooking {...booking} eventId={event.sourceId} />}
            </div>
        </article>
    )
}

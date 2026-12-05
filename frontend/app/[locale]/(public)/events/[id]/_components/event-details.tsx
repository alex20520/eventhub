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
import { TypographyPreset } from '@repo/core/typography'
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
                    <TypographyPreset key={key} as="span" preset="label" className={`
                        inline-flex min-h-6.5 w-fit max-w-full items-center rounded-full border
                        border-transparent bg-[#20211d] px-2.5 py-1 wrap-anywhere text-[#fffdf8]
                    `}>
                        {item.name}
                    </TypographyPreset>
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
                <BreadcrumbList className="items-start gap-2">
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
                            mb-4 max-w-212.5 font-display text-event-title leading-[1.13]
                            font-normal tracking-(--eventhub-tracking-hero) wrap-anywhere
                        `}>{event.title}</h1>
                        {event.description !== '' ? (
                            <p className={`
                                mb-7 max-w-175 text-base leading-[1.6] font-normal wrap-anywhere
                                whitespace-pre-wrap
                            `} data-event-lead="">
                                {event.description}
                            </p>
                        ) : null}
                        <TypographyPreset
                            as="div"
                            preset="body"
                            className="mt-auto flex flex-wrap gap-x-6 gap-y-3 pt-3"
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
                        </TypographyPreset>
                    </div>
                    <div aria-hidden="true" className={`
                        hidden self-start rounded-md border border-current/30
                        bg-(--event-artwork-color) px-3 py-5 text-center
                        md:grid
                    `}>
                        <span className="font-display text-[4rem] leading-none">
                            {dateParts.day}
                        </span>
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
                    min-w-0 space-y-8
                    md:space-y-12
                `}>
                    {event.body !== '' ? (
                        <section aria-labelledby="event-about">
                            <TypographyPreset
                                as="h2"
                                preset="section-title"
                                className="mb-4"
                                id="event-about"
                            >
                                {labels.event.about}
                            </TypographyPreset>
                            <TypographyPreset as="p" preset="typeset-event" className={`
                                whitespace-pre-wrap text-muted-foreground
                            `}>
                                {event.body}
                            </TypographyPreset>
                        </section>
                    ) : null}
                    {(event.programmeItems?.length ?? 0) > 0 ? (
                        <section aria-labelledby="event-programme">
                            <TypographyPreset
                                as="h2"
                                preset="section-title"
                                className="mb-4"
                                id="event-programme"
                            >
                                {labels.event.programme}
                            </TypographyPreset>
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
                            <TypographyPreset
                                as="h2"
                                preset="section-title"
                                className="mb-4"
                                id="event-speakers"
                            >
                                {labels.event.speakers}
                            </TypographyPreset>
                            <ul className={`
                                grid gap-4
                                md:grid-cols-2
                            `}>
                                {speakers.map((speaker) => (
                                    <li key={`${speaker.sourceId}:${speaker.position}`} className={`
                                        flex min-w-0 items-center gap-4 rounded-md border
                                        border-border bg-card p-4
                                    `}>
                                        <TypographyPreset
                                            as="span"
                                            preset="label"
                                            aria-hidden="true"
                                            className={`
                                                grid size-13 shrink-0 place-items-center
                                                rounded-[50%_50%_50%_12px] bg-(--poster-blue)
                                                text-(--eventhub-hero-surface)
                                            `}
                                        >
                                            {speaker.name
                                                .split(/\s+/)
                                                .slice(0, 2)
                                                .map((part) => part[0])
                                                .join('')}
                                        </TypographyPreset>
                                        <div className="min-w-0 wrap-anywhere">
                                            <TypographyPreset as="h3" preset="label">
                                                {speaker.name}
                                            </TypographyPreset>
                                            {speaker.bio !== null && speaker.bio !== '' ? (
                                                <TypographyPreset as="p" preset="body" className={`
                                                    mt-1 whitespace-pre-wrap text-muted-foreground
                                                `}>
                                                    {speaker.bio}
                                                </TypographyPreset>
                                            ) : null}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}
                    {event.venue ? (
                        <section aria-labelledby="event-venue">
                            <TypographyPreset
                                as="h2"
                                preset="section-title"
                                className="mb-4"
                                id="event-venue"
                            >
                                {labels.event.venue}
                            </TypographyPreset>
                            <div className="rounded-md bg-muted p-6 wrap-anywhere">
                                <TypographyPreset as="h3" preset="label" className="mb-2">
                                    {event.venue.name}
                                </TypographyPreset>
                                {event.venue.address !== null && event.venue.address !== '' ? (
                                    <TypographyPreset
                                        as="p"
                                        preset="body"
                                        className="text-muted-foreground"
                                    >
                                        {event.venue.address}
                                    </TypographyPreset>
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

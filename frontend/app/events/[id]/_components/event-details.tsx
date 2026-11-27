import type { Locale } from '#/i18n/messages'
import type { EventView } from '@/events/[id]/event-response'

import { CalendarDaysIcon, ChevronRightIcon, ClockIcon, MapPinIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'
import { formatTimezoneLabel } from '#/utils/timezone'
import { BookingPanel, MobileBookingBar } from '@/events/[id]/_components/booking-panel'
import {
    eventFactsGridClassName,
    eventHeroClassName,
    eventHeroGridClassName,
} from '@/events/[id]/_components/event-layout'
import { EventProgramme } from '@/events/[id]/_components/event-programme'
import { bookingAvailability } from '@/events/[id]/event-booking'

export interface EventDetailsProps extends Omit<EventView, 'sourceId'> {
    locale: Locale
}

export function EventDetails({ locale, ...event }: EventDetailsProps) {
    const labels = getMessages(locale)
    const start = new Date(event.startsAt)
    const dateParts = new Intl.DateTimeFormat(locale, {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone: event.timezone,
    }).formatToParts(start)
    const registrationOpensAt =
        event.registrationOpensAt === null ? null : new Date(event.registrationOpensAt)
    const state = bookingAvailability(event.availability, BigInt(event.amountMinor) === 0n)
    const priceLabel = eventPrice(event, locale)
    const closedDescription =
        event.availability.reason === 'capacity_conflict'
            ? labels.booking.registrationClosedText
            : labels.booking.closedText
    const booking = {
        availability: state,
        available: event.availability.availableSeats,
        capacity: event.capacity,
        closedDescription: state === 'soldOut' ? labels.booking.soldOutText : closedDescription,
        locale,
        opensAtLabel:
            registrationOpensAt === null
                ? undefined
                : `${new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeStyle: 'short', timeZone: event.timezone }).format(registrationOpensAt)} · ${formatTimezoneLabel(event.timezone, registrationOpensAt, locale)}`,
        priceLabel,
    }
    return (
        <article className={`
            pb-20
            md:pb-0
        `}>
            <nav
                aria-label={labels.event.breadcrumb}
                className="mb-6 flex items-start gap-2 text-xs text-muted-foreground"
            >
                <Link className={`
                    shrink-0
                    hover:underline
                `} href={localizedPath('/affiche', locale)}>
                    {labels.shell.affiche}
                </Link>
                <ChevronRightIcon aria-hidden="true" className="size-3.5 shrink-0" />
                <span className="wrap-anywhere">{event.title}</span>
            </nav>
            <header className={eventHeroClassName}>
                <div className={eventHeroGridClassName}>
                    <div className="flex min-w-0 flex-col">
                        <h1 className={`
                            mb-7 max-w-212.5 font-display text-hero-mobile leading-[1.13]
                            font-normal tracking-(--eventhub-tracking-hero) wrap-anywhere
                            md:text-hero
                        `}>{event.title}</h1>
                        <div className={`
                            mt-auto flex flex-wrap gap-x-6 gap-y-3 text-sm
                            text-(--eventhub-hero-ink)
                        `}>
                            <p className="flex items-start gap-2">
                                <CalendarDaysIcon
                                    aria-hidden="true"
                                    className="mt-0.5 size-4.5 shrink-0"
                                />
                                <time dateTime={event.startsAt}>
                                    {new Intl.DateTimeFormat(locale, {
                                        dateStyle: 'long',
                                        timeStyle: 'short',
                                        timeZone: event.timezone,
                                    }).format(start)}
                                </time>
                            </p>
                            <p className="flex items-start gap-2">
                                <ClockIcon
                                    aria-hidden="true"
                                    className="mt-0.5 size-4.5 shrink-0"
                                />
                                {formatTimezoneLabel(event.timezone, start, locale)}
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
                        hidden self-start rounded-md border border-current/30 px-3 py-5 text-center
                        md:grid
                    `}>
                        <span className="font-display text-[64px] leading-none">
                            {dateParts.find(({ type }) => type === 'day')?.value}
                        </span>
                        <span className="mt-2 text-xs font-extrabold tracking-[.12em] uppercase">
                            {dateParts.find(({ type }) => type === 'month')?.value}
                        </span>
                        <span className="mt-2 text-xs font-extrabold tracking-[.12em] uppercase">
                            {dateParts.find(({ type }) => type === 'year')?.value}
                        </span>
                    </div>
                </div>
            </header>
            <div className={eventFactsGridClassName}>
                <div className={`
                    min-w-0 space-y-8.5
                    md:space-y-11
                `}>
                    <section aria-labelledby="event-about">
                        <h2 className={`
                            mb-4.5 font-display text-section-mobile
                            md:text-2xl
                        `} id="event-about">
                            {labels.event.about}
                        </h2>
                        <p className={`
                            max-w-prose wrap-anywhere whitespace-pre-wrap text-muted-foreground
                        `}>{event.description}</p>
                    </section>
                    {event.programme !== null && event.programme !== '' ? (
                        <section aria-labelledby="event-programme">
                            <h2 className={`
                                mb-4.5 font-display text-section-mobile leading-[1.3] font-normal
                                md:text-2xl
                            `} id="event-programme">
                                {labels.event.programme}
                            </h2>
                            <EventProgramme programme={event.programme} />
                        </section>
                    ) : null}
                    {event.speakers?.length ? (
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
                                {event.speakers.map((speaker) => (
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
                <div className={state === 'open' || state === 'free' ? `
                    hidden
                    md:block
                ` : 'block'}>
                    <BookingPanel {...booking} />
                </div>
            </div>
            <div className="md:hidden">
                <MobileBookingBar {...booking} />
            </div>
        </article>
    )
}

import type { Locale, Messages } from '#/i18n/messages'
import type { EventView } from '@/events/[id]/event-response'

import { Card, CardContent, CardHeader } from '@repo/core/card'
import { CalendarDaysIcon, UsersIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'
import { formatTimezoneLabel } from '#/utils/timezone'
import {
    eventFactsGridClassName,
    eventHeroClassName,
    eventHeroGridClassName,
} from '@/events/[id]/_components/event-layout'

export interface EventDetailsProps extends Omit<EventView, 'sourceId'> {
    locale: Locale
}

function capacityLabel(count: number, locale: Locale): string {
    const form = new Intl.PluralRules(locale, { type: 'cardinal' }).select(count)
    const templates: Record<string, string> =
        locale === 'ru'
            ? {
                  few: '{n} человека',
                  many: '{n} человек',
                  one: '{n} человек',
                  other: '{n} человека',
                  two: '{n} человека',
                  zero: '{n} человек',
              }
            : {
                  few: '{n} seats',
                  many: '{n} seats',
                  one: '{n} seat',
                  other: '{n} seats',
                  two: '{n} seats',
                  zero: '{n} seats',
              }

    return (templates[form] ?? '{n}').replace('{n}', new Intl.NumberFormat(locale).format(count))
}

function EventHeading({
    locale,
    startsAt,
    timezone,
    title,
}: Pick<EventDetailsProps, 'locale' | 'startsAt' | 'timezone' | 'title'>) {
    const start = new Date(startsAt)
    const formatter = new Intl.DateTimeFormat(locale, {
        day: 'numeric',
        month: 'long',
        timeZone: timezone,
        year: 'numeric',
    })
    const dateParts = formatter.formatToParts(start)

    return (
        <header className={eventHeroClassName}>
            <div className={eventHeroGridClassName}>
                <h1 className={`
                    max-w-[850px] font-display text-hero-mobile leading-[1.13] font-normal
                    tracking-(--eventhub-tracking-hero) wrap-anywhere
                    md:text-hero
                `}>{title}</h1>
                <div aria-hidden="true" className={`
                    hidden rounded-md border border-[currentColor]/30 px-3 py-5 text-center
                    md:grid
                `}>
                    <span className="font-display text-[64px] leading-none">
                        {dateParts.find(({ type }) => type === 'day')?.value}
                    </span>
                    <span className="mt-2 text-xs font-extrabold tracking-[0.12em] uppercase">
                        {dateParts.find(({ type }) => type === 'month')?.value}
                    </span>
                    <span className="mt-2 text-xs font-extrabold tracking-[0.12em] uppercase">
                        {dateParts.find(({ type }) => type === 'year')?.value}
                    </span>
                </div>
            </div>
        </header>
    )
}

function EventFacts({
    capacity,
    labels,
    locale,
    startsAt,
    timezone,
}: Pick<EventDetailsProps, 'capacity' | 'locale' | 'startsAt' | 'timezone'> & {
    labels: Messages['event']
}) {
    const start = new Date(startsAt)
    const date = new Intl.DateTimeFormat(locale, {
        dateStyle: 'long',
        timeStyle: 'short',
        timeZone: timezone,
    }).format(start)

    return (
        <Card className="gap-4">
            <CardHeader>
                <h2 className={`
                    font-display text-[21px] leading-[1.28] font-normal tracking-tight
                    md:text-xl
                `}>{labels.facts}</h2>
            </CardHeader>
            <CardContent>
                <dl className="grid gap-4 text-sm">
                    <div>
                        <dt className="flex items-center gap-3 font-bold">
                            <CalendarDaysIcon
                                aria-hidden="true"
                                className="size-5 shrink-0 text-primary-hover"
                            />
                            {labels.startsAt}
                        </dt>
                        <dd className="pl-8 wrap-anywhere text-muted-foreground">
                            <time dateTime={startsAt}>{date}</time>
                            {' · '}
                            {formatTimezoneLabel(timezone, start, locale)}
                        </dd>
                    </div>
                    <div className="border-t border-border pt-4">
                        <dt className="flex items-center gap-3 font-bold">
                            <UsersIcon
                                aria-hidden="true"
                                className="size-5 shrink-0 text-primary-hover"
                            />
                            {labels.capacity}
                        </dt>
                        <dd className="pl-8 text-muted-foreground">
                            {capacityLabel(capacity, locale)}
                        </dd>
                    </div>
                </dl>
            </CardContent>
        </Card>
    )
}

export function EventDetails({
    capacity,
    description,
    descriptionEn,
    locale,
    speakers,
    startsAt,
    timezone,
    title,
    titleEn,
    venue,
}: EventDetailsProps) {
    const labels = getMessages(locale).event
    const displayTitle = locale === 'en' ? (titleEn ?? title) : title
    const displayDescription = locale === 'en' ? (descriptionEn ?? description) : description

    return (
        <article>
            <EventHeading
                locale={locale}
                title={displayTitle}
                startsAt={startsAt}
                timezone={timezone}
            />
            <div className={eventFactsGridClassName}>
                <div className="space-y-8">
                    <section aria-labelledby="event-about">
                        <h2
                            className="mb-4 font-display text-section-mobile md:text-2xl"
                            id="event-about"
                        >
                            {labels.about}
                        </h2>
                        <p className="max-w-prose wrap-anywhere whitespace-pre-wrap text-muted-foreground">
                            {displayDescription}
                        </p>
                    </section>
                    {speakers?.length ? (
                        <section aria-labelledby="event-speakers">
                            <h2
                                className="mb-4 font-display text-section-mobile md:text-2xl"
                                id="event-speakers"
                            >
                                {labels.speakers}
                            </h2>
                            <ul className="space-y-4">
                                {speakers.map((speaker) => {
                                    const bio =
                                        locale === 'en'
                                            ? (speaker.bioEn ?? speaker.bioRu)
                                            : (speaker.bioRu ?? speaker.bioEn)
                                    return (
                                        <li key={`${speaker.sourceId}:${speaker.position}`}>
                                            <h3 className="font-semibold">{speaker.name}</h3>
                                            {bio ? (
                                                <p className="max-w-prose whitespace-pre-wrap text-muted-foreground">
                                                    {bio}
                                                </p>
                                            ) : null}
                                        </li>
                                    )
                                })}
                            </ul>
                        </section>
                    ) : null}
                    {venue ? (
                        <section aria-labelledby="event-venue">
                            <h2
                                className="mb-4 font-display text-section-mobile md:text-2xl"
                                id="event-venue"
                            >
                                {labels.venue}
                            </h2>
                            <p className="font-semibold">{venue.name}</p>
                            {venue.address ? (
                                <p className="text-muted-foreground">{venue.address}</p>
                            ) : null}
                        </section>
                    ) : null}
                </div>
                <EventFacts
                    capacity={capacity}
                    labels={labels}
                    locale={locale}
                    startsAt={startsAt}
                    timezone={timezone}
                />
            </div>
        </article>
    )
}

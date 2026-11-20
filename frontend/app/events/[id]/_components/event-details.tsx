import type { Locale, Messages } from '#/i18n/messages'

import { Card, CardContent, CardHeader } from '@repo/core/card'
import { CalendarDaysIcon, UsersIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'
import { formatTimezoneLabel } from '#/utils/timezone'
import {
    eventFactsGridClassName,
    eventHeroClassName,
    eventHeroGridClassName,
} from '@/events/[id]/_components/event-layout'

export interface EventDetailsProps {
    capacity: number
    description: string
    locale: Locale
    startsAt: string
    timezone: string
    title: string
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
    locale,
    startsAt,
    timezone,
    title,
}: EventDetailsProps) {
    const labels = getMessages(locale).event

    return (
        <article>
            <EventHeading locale={locale} title={title} startsAt={startsAt} timezone={timezone} />
            <div className={eventFactsGridClassName}>
                <section aria-labelledby="event-about">
                    <h2 className={`
                        mb-[18px] font-display text-section-mobile leading-[1.3]
                        md:text-2xl
                    `} id="event-about">
                        {labels.about}
                    </h2>
                    <p className={`
                        max-w-prose wrap-anywhere whitespace-pre-wrap text-muted-foreground
                    `}>{description}</p>
                </section>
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

import type { MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import { Card, CardContent } from '@repo/core/card'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { CabinetReschedule } from '@/[locale]/(private)/cabinet/_components/cabinet-reschedule'

export function CabinetEvent({ item, locale }: { item: MyRegistrationItem; locale: Locale }) {
    const labels = getMessages(locale)
    const text = labels.cabinet.eventDetails
    const { event } = item
    const start = new Date(event.startsAt)
    const end = event.endsAt === null ? null : new Date(event.endsAt)

    return (
        <section aria-label={text.title}>
            <Card>
                <CardContent className="grid">
                    <TypographyPreset as="h2" preset="section-title">
                        {event.title}
                    </TypographyPreset>
                    <dl className="grid gap-4">
                        <div className="grid gap-1">
                            <TypographyPreset
                                as="dt"
                                preset="label"
                                className="text-muted-foreground"
                            >
                                {text.startsAt}
                            </TypographyPreset>
                            <dd>
                                <time dateTime={event.startsAt}>
                                    {formatDateTime(start, locale, event.timezone)}
                                </time>
                                {' · '}
                                {formatTimezoneLabel(event.timezone, start, locale)}
                            </dd>
                        </div>
                        {end !== null && event.endsAt !== null ? (
                            <div className="grid gap-1">
                                <TypographyPreset
                                    as="dt"
                                    preset="label"
                                    className="text-muted-foreground"
                                >
                                    {text.endsAt}
                                </TypographyPreset>
                                <dd>
                                    <time dateTime={event.endsAt}>
                                        {formatDateTime(end, locale, event.timezone)}
                                    </time>
                                    {' · '}
                                    {formatTimezoneLabel(event.timezone, end, locale)}
                                </dd>
                            </div>
                        ) : null}
                        <div className="grid gap-1">
                            <TypographyPreset
                                as="dt"
                                preset="label"
                                className="text-muted-foreground"
                            >
                                {text.timezone}
                            </TypographyPreset>
                            <dd>{event.timezone}</dd>
                        </div>
                    </dl>
                    <CabinetReschedule event={event} locale={locale} />
                    {!event.published ? (
                        <div className="grid gap-2">
                            <p className={typographyPresetVariants({ preset: 'label' })}>
                                {labels.event.unpublished}
                            </p>
                            <p className="text-muted-foreground">{text.unpublishedText}</p>
                        </div>
                    ) : null}
                    <Link
                        href={localizedPath(`/events/${encodeURIComponent(item.eventId)}`, locale)}
                        prefetch={false}
                        className={buttonVariants({
                            variant: 'outline',
                            className: 'justify-self-start whitespace-normal',
                        })}
                    >
                        {labels.cabinet.openEvent}
                    </Link>
                </CardContent>
            </Card>
        </section>
    )
}

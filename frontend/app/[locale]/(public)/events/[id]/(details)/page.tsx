import { buttonVariants } from '@repo/core/button'
import { TypographyPreset } from '@repo/core/typography'
import { connection } from 'next/server'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { clientEnvironment } from '#/env/client'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { readInitialEventBooking } from '#/server/event-booking'
import { EventDetails } from '@/[locale]/(public)/events/[id]/_components/event-details'
import EventError from '@/[locale]/(public)/events/[id]/_components/event-error'
import EventNotFound from '@/[locale]/(public)/events/[id]/_components/event-not-found'
import { EventUnpublished } from '@/[locale]/(public)/events/[id]/_components/event-unpublished'
import { loadEvent } from '@/[locale]/(public)/events/[id]/event-loader'

export const instant = false

interface EventPageProps {
    params: Promise<{ id: string }>
}

export async function generateMetadata({ params }: EventPageProps) {
    await connection()
    const { id } = await params
    const locale = await getLocale()
    const event = await loadEvent(id, locale)

    if (event === null || 'requestId' in event || 'status' in event) {
        return { robots: { index: false } }
    }

    const url = (language: string) =>
        new URL(
            `/${language}/events/${encodeURIComponent(id)}`,
            clientEnvironment.NEXT_PUBLIC_FRONT_URL,
        ).href
    return {
        title: event.title,
        description: event.description || event.body || event.title,
        alternates: { canonical: url(locale), languages: { ru: url('ru'), en: url('en') } },
    }
}

export default async function EventPage({ params }: EventPageProps) {
    const { id } = await params
    await connection()
    const locale = await getLocale()
    const event = await loadEvent(id, locale)
    const labels = getMessages(locale)

    if (event === null) {
        return <EventNotFound labels={labels.notFound} locale={locale} />
    }

    if ('requestId' in event) {
        return (
            <EventError
                cabinet={labels.shell.myEvents}
                locale={locale}
                id={id}
                labels={labels.error}
                requestId={event.requestId}
            />
        )
    }

    if ('status' in event) {
        return event.event === undefined ? (
            <EventUnpublished locale={locale} />
        ) : (
            <>
                <TypographyPreset
                    as="p"
                    preset="label"
                    className="mb-6 rounded-md border border-border bg-muted p-4"
                >
                    {labels.event.unpublished}
                </TypographyPreset>
                <EventDetails {...event.event} locale={locale} unpublished />
            </>
        )
    }

    const initialBooking = await readInitialEventBooking(event)
    const registerHref = localizedPath(`/events/${encodeURIComponent(id)}/registration`, locale)
    const { registration, status } = initialBooking.own
    return (
        <QuerySnapshot
            queryKey={participantKeys.booking(initialBooking.own.owner, locale, event.sourceId)}
            data={initialBooking}
        >
            <noscript>
                {registration ? (
                    <a
                        className={buttonVariants()}
                        href={localizedPath(
                            `/cabinet/event-registrations/${encodeURIComponent(registration.groupId)}`,
                            locale,
                        )}
                    >
                        {labels.registration.openApplication}
                    </a>
                ) : null}
                {status === 'failed' ? (
                    <TypographyPreset as="p" preset="body">
                        {labels.booking.readFailed}
                    </TypographyPreset>
                ) : null}
                {event.availability.canRegister && (
                    <>
                        {status === 'ready' && !registration && (
                            <a className={buttonVariants()} href={registerHref}>
                                {labels.booking.register}
                            </a>
                        )}
                        <a
                            className={buttonVariants({ variant: 'outline' })}
                            href={`${registerHref}?mode=group`}
                        >
                            {labels.booking.registerColleagues}
                        </a>
                    </>
                )}
            </noscript>
            <EventDetails {...event} locale={locale} />
        </QuerySnapshot>
    )
}

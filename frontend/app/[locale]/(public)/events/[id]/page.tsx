import { connection } from 'next/server'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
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
    const event = await loadEvent(id, await getLocale())
    return {
        robots: event === null || 'requestId' in event || 'status' in event ? { index: false } : {},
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
                <p className="mb-6 rounded-md border border-border bg-muted p-4 font-semibold">
                    {labels.event.unpublished}
                </p>
                <EventDetails {...event.event} locale={locale} unpublished />
            </>
        )
    }

    const initialBooking = await readInitialEventBooking(event)
    return (
        <QuerySnapshot
            queryKey={participantKeys.booking(initialBooking.own.owner, locale, event.sourceId)}
            data={initialBooking}
        >
            <EventDetails {...event} locale={locale} />
        </QuerySnapshot>
    )
}

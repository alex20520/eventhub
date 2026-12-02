import { connection } from 'next/server'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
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
        return <EventUnpublished locale={locale} />
    }

    return <EventDetails {...event} locale={locale} />
}

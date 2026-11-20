import { nanoid } from 'nanoid'
import { connection } from 'next/server'
import { cache } from 'react'

import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import logger from '#/observability/logger'
import { EventDetails } from '@/events/[id]/_components/event-details'
import EventError from '@/events/[id]/_components/event-error'
import EventNotFound from '@/events/[id]/_components/event-not-found'
import { eventResponseSchema } from '@/events/[id]/event-response'

export const instant = false

interface EventPageProps {
    params: Promise<{ id: string }>
}

const fetchEvent = cache(async (id: string) =>
    fetch(`${serverEnvironment.BACK_INTERNAL_URL}/api/v1/events/${encodeURIComponent(id)}`, {
        cache: 'no-store',
        signal: AbortSignal.timeout(10_000),
    }),
)

async function loadEvent(id: string) {
    try {
        const response = await fetchEvent(id)

        if (response.status === 404) {
            return null
        }

        if (!response.ok) {
            throw new Error(`Event API returned HTTP ${response.status}`)
        }

        return eventResponseSchema.parse(await response.json()).event
    } catch (error) {
        const requestId = `EH-REQ-${nanoid(8).toUpperCase()}`
        logger.error({ err: error, requestId }, 'Could not load the event')
        return { requestId }
    }
}

export async function generateMetadata({ params }: EventPageProps) {
    const { id } = await params
    const response = await fetchEvent(id).catch(() => null)

    return {
        robots: response?.ok === true ? {} : { index: false },
    }
}

export default async function EventPage({ params }: EventPageProps) {
    const { id } = await params
    await connection()
    const [event, locale] = await Promise.all([loadEvent(id), getLocale()])
    const labels = getMessages(locale)

    if (event === null) {
        return <EventNotFound labels={labels.notFound} />
    }

    if ('requestId' in event) {
        return (
            <EventError
                cabinet={labels.shell.myEvents}
                id={id}
                labels={labels.error}
                requestId={event.requestId}
            />
        )
    }

    return <EventDetails {...event} locale={locale} />
}

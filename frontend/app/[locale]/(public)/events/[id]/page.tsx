import type { Locale } from '#/i18n/messages'
import type { EventView } from '@/[locale]/(public)/events/[id]/event-response'

import { getEvent } from '@repo/api'
import { nanoid } from 'nanoid'
import { connection } from 'next/server'
import { cache } from 'react'

import { serverEnvironment } from '#/env/server'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import logger from '#/observability/logger'
import { EventDetails } from '@/[locale]/(public)/events/[id]/_components/event-details'
import EventError from '@/[locale]/(public)/events/[id]/_components/event-error'
import EventNotFound from '@/[locale]/(public)/events/[id]/_components/event-not-found'
import { EventUnpublished } from '@/[locale]/(public)/events/[id]/_components/event-unpublished'
import { eventResponseSchema } from '@/[locale]/(public)/events/[id]/event-response'

export const instant = false

interface EventPageProps {
    params: Promise<{ id: string }>
}

type LoadedEvent = EventView | { requestId: string } | { status: 'unpublished' } | null

const loadEvent = cache(async (id: string, locale: Locale): Promise<LoadedEvent> => {
    try {
        const result = await getEvent({
            path: { locale, sourceId: id },
            baseUrl: serverEnvironment.BACK_INTERNAL_URL,
            cache: 'no-store',
            signal: AbortSignal.timeout(10_000),
            validator: { response: eventResponseSchema },
        })

        if (result.response?.status === 404) {
            return null
        }

        if (result.error !== undefined || result.data === undefined) {
            throw new Error('Could not read event response', { cause: result.error })
        }

        const parsed = eventResponseSchema.parse(result.data)
        // Public rendering never forwards private data, even if API supplied it.
        return parsed.status === 'unpublished' ? { status: parsed.status } : parsed.event
    } catch (error) {
        const requestId = `EH-REQ-${nanoid(8).toUpperCase()}`
        logger.error({ err: error, requestId }, 'Could not load the event')
        return { requestId }
    }
})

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

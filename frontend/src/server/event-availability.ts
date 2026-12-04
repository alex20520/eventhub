import type { Locale } from '#/i18n/messages'

import { getEvent } from '@repo/api'

import { serverEnvironment } from '#/env/server'
import { eventAvailability } from '#/modules/events/booking-availability'

import 'server-only'

export async function readEventAvailability(eventId: string, locale: Locale) {
    const result = await getEvent({
        path: { locale, sourceId: eventId },
        baseUrl: serverEnvironment.BACK_INTERNAL_URL,
        cache: 'no-store',
        signal: AbortSignal.timeout(10_000),
    })

    if (
        result.response?.status !== 200 ||
        result.error !== undefined ||
        result.data === undefined
    ) {
        throw new Error('event_unavailable')
    }

    const { data } = result

    if (data.status === 'unpublished') {
        throw new Error('event_unpublished')
    }
    return eventAvailability(data.event)
}

import type { Locale } from '#/i18n/messages'
import type { EventView } from '@/[locale]/(public)/events/[id]/event-response'

import { getEvent } from '@repo/api'
import { nanoid } from 'nanoid'
import { cache } from 'react'

import { serverEnvironment } from '#/env/server'
import logger from '#/observability/logger'
import { eventResponseSchema } from '@/[locale]/(public)/events/[id]/event-response'

type LoadedEvent = EventView | { requestId: string } | { status: 'unpublished' } | null

export const loadEvent = cache(async (id: string, locale: Locale): Promise<LoadedEvent> => {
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
        return parsed.status === 'unpublished' ? { status: parsed.status } : parsed.event
    } catch (error) {
        const requestId = `EH-REQ-${nanoid(8).toUpperCase()}`
        logger.error({ err: error, requestId }, 'Could not load the event')
        return { requestId }
    }
})

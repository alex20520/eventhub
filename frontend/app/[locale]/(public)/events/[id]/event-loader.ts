import type { Locale } from '#/i18n/messages'
import type { EventView } from '@/[locale]/(public)/events/[id]/event-response'

import { getEvent } from '@repo/api'
import { nanoid } from 'nanoid'
import { cookies } from 'next/headers'
import { cache } from 'react'

import logger from '#/observability/logger'
import { participantClient, readParticipantSessionToken } from '#/server/participant-session'
import { checkEventTimezone } from '@/[locale]/(public)/events/[id]/event-response'

type LoadedEvent =
    | EventView
    | { event?: EventView; status: 'unpublished' }
    | { requestId: string }
    | null

export const loadEvent = cache(async (id: string, locale: Locale): Promise<LoadedEvent> => {
    try {
        let token = readParticipantSessionToken(await cookies())
        const signal = AbortSignal.timeout(10_000)
        const read = async (credential: string | null) =>
            getEvent({
                client: await participantClient(credential ?? undefined),
                path: { locale, sourceId: id },
                signal,
            })

        let result = await read(token)

        if (result.response?.status === 401 && token !== null) {
            token = null
            result = await read(null)
        }

        if (result.response?.status === 404) {
            return null
        }

        if (result.error !== undefined || result.data === undefined) {
            throw new Error('Could not read event response', { cause: result.error })
        }

        const { data } = result

        if (data.status === 'unpublished') {
            return token !== null && 'event' in data
                ? { status: data.status, event: checkEventTimezone(data.event) }
                : { status: data.status }
        }
        return checkEventTimezone(data.event)
    } catch (error) {
        const requestId = `EH-REQ-${nanoid(8).toUpperCase()}`
        logger.error({ err: error, requestId }, 'Could not load the event')
        return { requestId }
    }
})

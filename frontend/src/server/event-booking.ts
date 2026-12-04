import type { EventView } from '@repo/api'

import type { EventBookingSnapshot } from '#/modules/events/booking-availability'

import { eventAvailability } from '#/modules/events/booking-availability'
import { CabinetSessionError, getParticipantCabinet } from '#/server/cabinet-adapter'

import 'server-only'

export async function readPersonalBooking(
    eventId: string,
    expectedOwner?: string | null,
): Promise<EventBookingSnapshot['own']> {
    let owner: string | null = null
    const empty = { registration: null, remainingMs: null }

    try {
        const cabinet = await getParticipantCabinet()
        owner = cabinet.ownerUserId

        if (expectedOwner !== undefined && owner !== expectedOwner) {
            return { ...empty, owner: null, status: 'changed' }
        }

        const result = await cabinet.getOwnActiveEventRegistration(eventId)

        if (result.response?.status !== 200 || !result.data) {
            return { ...empty, owner, status: 'failed' }
        }

        const { registration } = result.data
        const serverTime = Date.parse(result.response.headers.get('date') ?? '')

        if (registration?.status === 'pending_payment' && !Number.isFinite(serverTime)) {
            return { ...empty, owner, status: 'failed' }
        }

        const remainingMs =
            registration?.status === 'pending_payment'
                ? Math.max(0, Date.parse(registration.holdExpiresAt) - serverTime)
                : null
        return { owner, registration, remainingMs, status: 'ready' }
    } catch (error) {
        if (error instanceof CabinetSessionError && error.status === 401) {
            return { ...empty, owner: null, status: expectedOwner != null ? 'changed' : 'ready' }
        }
        return { ...empty, owner, status: 'failed' }
    }
}

export async function readInitialEventBooking(event: EventView): Promise<EventBookingSnapshot> {
    return {
        availability: eventAvailability(event),
        own: await readPersonalBooking(event.sourceId),
    }
}

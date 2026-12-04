import type { EventView } from '@repo/api'

import { zEventAvailability, zMyActiveEventRegistrationResponse } from '@repo/api/schemas'
import { z } from 'zod'

export const bookingAvailabilityResponseSchema = z.object({
    availability: zEventAvailability,
    capacity: z.number().int().nonnegative(),
    free: z.boolean(),
})

export type BookingAvailabilityResponse = z.infer<typeof bookingAvailabilityResponseSchema>

export function eventAvailability(event: EventView): BookingAvailabilityResponse {
    return {
        availability: event.availability,
        capacity: event.capacity,
        free: BigInt(event.amountMinor) === 0n,
    }
}

const personalBookingSchema = z.object({
    owner: z.uuid().nullable(),
    status: z.enum(['ready', 'failed', 'changed']),
    registration: zMyActiveEventRegistrationResponse.shape.registration,
    remainingMs: z.number().nonnegative().nullable(),
})

export const eventBookingSnapshotSchema = z.object({
    availability: bookingAvailabilityResponseSchema.nullable(),
    own: personalBookingSchema,
})

export type EventBookingSnapshot = z.infer<typeof eventBookingSnapshotSchema>

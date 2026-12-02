import { zEventAvailability } from '@repo/api/schemas'
import { z } from 'zod'

export const bookingAvailabilityResponseSchema = z.object({
    availability: zEventAvailability,
    capacity: z.number().int().nonnegative(),
    free: z.boolean(),
})

export type BookingAvailabilityResponse = z.infer<typeof bookingAvailabilityResponseSchema>

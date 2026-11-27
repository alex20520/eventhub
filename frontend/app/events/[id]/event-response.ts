import { zEventResponse } from '@repo/api/schemas'
import { z } from 'zod'

const publishedEventResponseSchema = zEventResponse.extend({
    schemaVersion: z.literal(1),
    status: z.never().optional(),
    event: zEventResponse.shape.event.extend({
        timezone: z.string().refine((timeZone) => {
            try {
                Intl.DateTimeFormat('en', { timeZone })
                return true
            } catch {
                return false
            }
        }, 'Unsupported event time zone'),
    }),
})

/**
 * Migration adapter: deploy before the SDK/API introduces the unpublished union. Generated files
 * remain the source of the full event contract.
 */
export const eventResponseSchema = z.union([
    publishedEventResponseSchema,
    z
        .object({
            schemaVersion: z.literal(1),
            status: z.literal('unpublished'),
            event: publishedEventResponseSchema.shape.event.optional(),
        })
        .strict(),
])

export type EventView = z.infer<typeof publishedEventResponseSchema>['event']

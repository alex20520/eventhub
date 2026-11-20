import { z } from 'zod'

export const eventResponseSchema = z.object({
    schemaVersion: z.literal(1),
    event: z.object({
        sourceId: z.string(),
        title: z.string(),
        description: z.string(),
        startsAt: z.iso.datetime({ offset: true }),
        timezone: z.string().refine((timeZone) => {
            try {
                Intl.DateTimeFormat('en', { timeZone })
                return true
            } catch {
                return false
            }
        }, 'Unsupported event time zone'),
        capacity: z.number().int().nonnegative(),
    }),
})

import { z } from 'zod'

export const eventResponseSchema = z.object({
    schemaVersion: z.literal(1),
    event: z.object({
        sourceId: z.string(),
        title: z.string(),
        titleEn: z.string().nullish(),
        description: z.string(),
        descriptionEn: z.string().nullish(),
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
        speakers: z
            .array(
                z.object({
                    sourceId: z.string(),
                    position: z.number().int(),
                    name: z.string(),
                    bioRu: z.string().nullable(),
                    bioEn: z.string().nullable(),
                }),
            )
            .optional(),
        venue: z
            .object({
                name: z.string(),
                address: z.string().nullable(),
            })
            .nullish(),
    }),
})

export type EventView = z.infer<typeof eventResponseSchema>['event']

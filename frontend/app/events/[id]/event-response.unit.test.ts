import { describe, expect, it } from 'vitest'

import { eventResponseSchema } from '@/events/[id]/event-response'

function eventResponse(timezone: string) {
    return {
        schemaVersion: 1,
        event: {
            sourceId: 'one',
            title: 'EventHub',
            description: 'Event description',
            startsAt: '2026-12-10T10:00:00+03:00',
            timezone,
            capacity: 120,
        },
    }
}

describe('контракт мероприятия для отображения', () => {
    it.each(['Europe/Moscow', 'UTC', 'Asia/Kamchatka'])(
        'принимает поддерживаемый часовой пояс %s',
        (timezone) => {
            expect(eventResponseSchema.safeParse(eventResponse(timezone)).success).toBe(true)
        },
    )

    it.each(['Factory', 'Invalid/Zone', ''])(
        'отклоняет неподдерживаемую зону %s до рендеринга страницы',
        (timezone) => {
            const result = eventResponseSchema.safeParse(eventResponse(timezone))

            expect(result.success).toBe(false)
            expect(result.error?.issues[0]?.path).toStrictEqual(['event', 'timezone'])
        },
    )
})

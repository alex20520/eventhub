import { describe, expect, it } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import { eventResponseSchema } from '@/[locale]/(public)/events/[id]/event-response'

function eventResponse(timezone: string) {
    return {
        schemaVersion: 1,
        event: eventFixture({ timezone }),
    }
}

describe('контракт мероприятия для отображения', () => {
    it.each(['Europe/Moscow', 'UTC', 'Asia/Kamchatka'])(
        'принимает поддерживаемый часовой пояс %s',
        (timezone) => {
            expect(eventResponseSchema.safeParse(eventResponse(timezone)).success).toBe(true)
        },
    )

    it.each(['Invalid/Zone', ''])(
        'отклоняет неподдерживаемую зону %s до рендеринга страницы',
        (timezone) => {
            const result = eventResponseSchema.safeParse(eventResponse(timezone))

            expect(result.success).toBe(false)
            expect(JSON.stringify(result.error?.issues)).toContain('timezone')
        },
    )
})

describe('совместимость ответа снятия', () => {
    it.each([
        { error: 'event_not_found' },
        { status: 'unpublished' },
        { schemaVersion: 1, event: eventFixture(), status: 'unexpected' },
    ])('отклоняет тело вне контракта', (body) => {
        expect(eventResponseSchema.safeParse(body).success).toBe(false)
    })
})

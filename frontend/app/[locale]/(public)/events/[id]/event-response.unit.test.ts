import { describe, expect, it } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import { checkEventTimezone } from '@/[locale]/(public)/events/[id]/event-response'

describe('часовой пояс мероприятия', () => {
    it.each(['Europe/Moscow', 'UTC', 'Asia/Kamchatka'])('принимает %s', (timezone) => {
        const event = eventFixture({ timezone })
        expect(checkEventTimezone(event)).toBe(event)
    })

    it.each(['Invalid/Zone', ''])('отклоняет %s до рендеринга', (timezone) => {
        expect(() => checkEventTimezone(eventFixture({ timezone }))).toThrow(RangeError)
    })
})

import { describe, expect, it } from 'vitest'

import { formatEventInterval } from '#/modules/events/interval'

describe('диапазон и фактическая длительность мероприятия', () => {
    it.each(['ru', 'en'] as const)('показывает три часа на %s', (locale) => {
        expect(
            formatEventInterval(
                '2026-12-18T19:00:00+03:00',
                '2026-12-18T22:00:00+03:00',
                'Europe/Moscow',
                locale,
            ),
        ).toStrictEqual({
            range: '19:00\u201322:00',
            duration: locale === 'ru' ? '3 ч' : '3 h',
        })
    })

    it('не выдумывает неизвестный конец', () => {
        expect(
            formatEventInterval('2026-12-18T19:00:00+03:00', null, 'Europe/Moscow', 'ru'),
        ).toStrictEqual({ range: '19:00', duration: null })
    })

    it('сохраняет сутки, минуты и секундный остаток', () => {
        const value = formatEventInterval(
            '2026-12-18T23:00:00+03:00',
            '2026-12-20T01:02:03+03:00',
            'Europe/Moscow',
            'ru',
        )
        expect(value.duration).toBe('1 д 2 ч 2 мин 3 с')
        expect(value.range).toContain('20 дек. 2026')
    })

    it('показывает оба смещения и считает DST по абсолютным моментам', () => {
        const value = formatEventInterval(
            '2030-03-31T00:30:00Z',
            '2030-03-31T02:30:00Z',
            'Europe/Berlin',
            'en',
        )
        expect(value).toStrictEqual({
            range: '01:30 GMT+01:00\u201304:30 GMT+02:00',
            duration: '2 h',
        })
    })
})

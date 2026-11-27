import { describe, expect, it } from 'vitest'

import { eventPrice } from '#/modules/events/price'

describe('точная цена события', () => {
    it('показывает бесплатный вход на выбранном языке', () => {
        expect(eventPrice({ amountMinor: 0, currency: null }, 'ru')).toBe('Бесплатно')
        expect(eventPrice({ amountMinor: 0, currency: null }, 'en')).toBe('Free')
    })

    it('использует валюту API и её число дробных знаков', () => {
        expect(eventPrice({ amountMinor: 12_345, currency: 'USD' }, 'en')).toBe('$123.45')
        expect(eventPrice({ amountMinor: 12_345, currency: 'JPY' }, 'en')).toBe('¥12,345')
        expect(eventPrice({ amountMinor: 12_345, currency: 'KWD' }, 'en')).toContain('12.345')
    })

    it('не округляет строковый int64 через Number', () => {
        expect(eventPrice({ amountMinor: '9223372036854775807', currency: 'USD' }, 'en')).toBe(
            '$92,233,720,368,547,758.07',
        )
    })
})

import { describe, expect, it } from 'vitest'

import {
    checkoutCountdown,
    checkoutRemainingSeconds,
} from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-deadline'

const deadline = '2030-01-01T12:15:00Z'
const boundary = Date.parse(deadline)

describe('исходный срок checkout', () => {
    it.each([
        [boundary - 900_000, 900],
        [boundary - 1001, 2],
        [boundary - 1000, 1],
        [boundary - 1, 1],
        [boundary, 0],
        [boundary + 1, 0],
        [boundary + 900_000, 0],
    ])('считает оставшееся время при now=%i', (now, expected) => {
        expect(checkoutRemainingSeconds(deadline, now)).toBe(expected)
    })

    it('повторное открытие и пропущенные тики не меняют абсолютный срок', () => {
        expect(checkoutRemainingSeconds(deadline, boundary - 600_000)).toBe(600)
        expect(checkoutRemainingSeconds(deadline, boundary - 123_000)).toBe(123)
        expect(checkoutRemainingSeconds(deadline, boundary + 5000)).toBe(0)
        expect(checkoutRemainingSeconds('2030-01-01T15:15:00+03:00', boundary)).toBe(0)
    })

    it('null не получает искусственных пятнадцати минут', () => {
        expect(checkoutRemainingSeconds(null, boundary)).toBeNull()
    })

    it.each([
        [900, '15:00'],
        [61, '01:01'],
        [1, '00:01'],
        [0, '00:00'],
    ])('форматирует %i секунд', (seconds, expected) => {
        expect(checkoutCountdown(seconds)).toBe(expected)
    })
})

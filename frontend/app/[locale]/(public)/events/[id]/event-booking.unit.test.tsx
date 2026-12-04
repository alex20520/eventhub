import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it, vi } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import { EventDetails } from '@/[locale]/(public)/events/[id]/_components/event-details'

vi.mock('@/[locale]/(public)/events/[id]/_components/use-own-event-booking', () => ({
    useOwnEventBooking: () => ({ availability: null, ownBooking: { status: 'none' } }),
}))

describe('состояние записи из API', () => {
    it('открытая запись показывает точный остаток и действия', () => {
        const html = renderToStaticMarkup(
            <EventDetails
                {...eventFixture({ amountMinor: 12_345, currency: 'USD' })}
                locale="en"
            />,
        )
        expect(html).toContain('$123.45')
        expect(html).toContain('100 left')
        expect(html).toContain('Register colleagues')
    })

    it('ожидание открытия показывает время в зоне события и не предлагает новую запись', () => {
        const base = eventFixture()
        const html = renderToStaticMarkup(
            <EventDetails
                {...eventFixture({
                    registrationOpensAt: '2026-12-01T23:30:00Z',
                    availability: {
                        ...base.availability,
                        canRegister: false,
                        reason: 'registration_not_open',
                    },
                })}
                locale="en"
            />,
        )
        expect(html).toContain('Registration not open')
        expect(html).toContain('December 2, 2026')
        expect(html).toContain('disabled')
        expect(html).not.toContain('Register colleagues')
    })

    it.each(['no_seats', 'registration_closed', 'capacity_conflict'] as const)(
        'закрывает действия при %s',
        (reason) => {
            const base = eventFixture()
            const html = renderToStaticMarkup(
                <EventDetails
                    {...eventFixture({
                        availability: {
                            ...base.availability,
                            canRegister: false,
                            reason,
                            availableSeats: reason === 'registration_closed' ? 50 : 0,
                        },
                    })}
                    locale="en"
                />,
            )
            expect(html).toContain('Registration closed')
            expect(html).not.toContain('Register colleagues')
            expect(html).not.toContain('>Register<')
        },
    )

    it('конфликт вместимости объясняет сохранение существующих записей', () => {
        const base = eventFixture()
        const html = renderToStaticMarkup(
            <EventDetails
                {...eventFixture({
                    availability: {
                        ...base.availability,
                        canRegister: false,
                        reason: 'capacity_conflict',
                        availableSeats: 0,
                    },
                })}
                locale="en"
            />,
        )
        expect(html).toContain('after the organiser fixes capacity')
    })
})

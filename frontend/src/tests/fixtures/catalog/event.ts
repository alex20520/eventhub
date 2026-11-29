import type { EventView } from '@/[locale]/(public)/events/[id]/event-response'

export function eventFixture(overrides: Partial<EventView> = {}): EventView {
    return {
        sourceId: 'one',
        title: 'Updated event title',
        description: 'Updated event description',
        body: 'Updated event body',
        city: { code: 'moscow', name: 'Moscow' },
        topic: { code: 'frontend', name: 'Frontend' },
        programmeItems: [
            {
                id: 'registration',
                startsAt: '2026-12-11T02:30:00+03:00',
                title: 'Программа без перевода',
                description: 'Programme description',
            },
        ],
        startsAt: '2026-12-10T23:30:00Z',
        endsAt: '2026-12-11T02:30:00Z',
        timezone: 'Europe/Moscow',
        capacity: 120,
        amountMinor: 0,
        currency: null,
        registrationOpensAt: null,
        availability: {
            availableSeats: 100,
            canRegister: true,
            reason: null,
            calculatedAt: '2026-11-26T12:00:00Z',
        },
        venue: { name: 'Conference hall', address: '42 Main Street' },
        speakers: [
            {
                sourceId: 'two',
                position: 0,
                name: 'Anna',
                bio: 'Updated biography',
            },
            {
                sourceId: 'three',
                position: 1,
                name: 'Max',
                bio: 'Биография',
            },
        ],
        ...overrides,
    }
}

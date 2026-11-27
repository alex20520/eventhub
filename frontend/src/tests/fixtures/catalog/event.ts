import type { EventView } from '@/events/[id]/event-response'

export function eventFixture(overrides: Partial<EventView> = {}): EventView {
    return {
        sourceId: 'one',
        title: 'Updated event title',
        titleEn: 'Raw title must not override resolved title',
        description: 'Updated event description',
        descriptionEn: 'Raw description must not override resolved description',
        programme: 'Программа без перевода',
        startsAt: '2026-12-10T23:30:00Z',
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
                bioRu: null,
                bioEn: 'Raw biography',
            },
            {
                sourceId: 'three',
                position: 1,
                name: 'Max',
                bio: 'Биография',
                bioRu: 'Биография',
                bioEn: null,
            },
        ],
        ...overrides,
    }
}

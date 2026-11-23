import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it, vi } from 'vitest'

import EventPage from '@/events/[id]/page'

vi.mock('next/server', () => ({ connection: async () => undefined }))
vi.mock('#/i18n/locale', () => ({ getLocale: async () => 'en' }))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('#/observability/logger', () => ({ default: { error: vi.fn() } }))

describe('обработка ответа API на странице мероприятия', () => {
    it('показывает обновлённый перевод, связанных спикеров и площадку из одного ответа API', async () => {
        vi.mocked(fetch).mockResolvedValue(
            Response.json({
                schemaVersion: 1,
                event: {
                    sourceId: 'one',
                    title: 'Название на русском',
                    titleEn: 'Updated event title',
                    description: 'Описание на русском',
                    descriptionEn: 'Updated event description',
                    startsAt: '2026-12-10T10:00:00+03:00',
                    timezone: 'Europe/Moscow',
                    capacity: 120,
                    venue: { name: 'Conference hall', address: '42 Main Street' },
                    speakers: [
                        {
                            sourceId: 'two',
                            position: 0,
                            name: 'Anna',
                            bioRu: null,
                            bioEn: 'Updated biography',
                        },
                        {
                            sourceId: 'three',
                            position: 1,
                            name: 'Max',
                            bioRu: 'Биография',
                            bioEn: null,
                        },
                    ],
                },
            }),
        )

        const page = await EventPage({ params: Promise.resolve({ id: 'one' }) })
        const html = renderToStaticMarkup(page)

        expect(html).toContain('Updated event title')
        expect(html).toContain('Updated event description')
        expect(html).toContain('Conference hall')
        expect(html).toContain('42 Main Street')
        expect(html).toContain('Updated biography')
        expect(html).toContain('Биография')
    })

    it('показывает локальную ошибку с повтором и ID запроса для некорректной зоны', async () => {
        vi.mocked(fetch).mockResolvedValue(
            Response.json({
                schemaVersion: 1,
                event: {
                    sourceId: 'one',
                    title: 'EventHub',
                    description: 'Event description',
                    startsAt: '2026-12-10T10:00:00+03:00',
                    timezone: 'Invalid/Zone',
                    capacity: 120,
                },
            }),
        )

        const page = await EventPage({ params: Promise.resolve({ id: 'one' }) })
        const html = renderToStaticMarkup(page)

        expect(html).toContain('Could not load the event')
        expect(html).toContain('Retry')
        expect(html).toMatch(/EH-REQ-[\w-]{8}/)
        expect(html).not.toContain('Invalid time zone')
    })
})

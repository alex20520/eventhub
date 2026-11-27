import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it, vi } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import EventPage, { generateMetadata } from '@/events/[id]/page'

vi.mock('next/server', () => ({ connection: async () => undefined }))
vi.mock('#/i18n/locale', () => ({ getLocale: async () => 'en' }))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('#/observability/logger', () => ({ default: { error: vi.fn() } }))

async function renderEvent(event = eventFixture()) {
    vi.mocked(fetch).mockResolvedValue(Response.json({ schemaVersion: 1, event }))
    return renderToStaticMarkup(await EventPage({ params: Promise.resolve({ id: 'one' }) }))
}

describe('обработка ответа API на странице мероприятия', () => {
    it('использует разрешённый сервером перевод и русский fallback по полям', async () => {
        const html = await renderEvent()

        for (const text of [
            'Updated event title',
            'Updated event description',
            'Conference hall',
            '42 Main Street',
            'Updated biography',
            'Биография',
            'Программа без перевода',
            'Programme',
        ]) {
            expect(html).toContain(text)
        }

        expect(html).not.toContain('Raw title')
        expect(fetch).toHaveBeenCalledWith(
            'http://backend.example.test/api/v1/events/one?locale=en',
            expect.objectContaining({ cache: 'no-store' }),
        )
        // The UTC date is Dec 10; the event's local date is Dec 11, at 02:30.
        expect(html).toContain('December 11, 2026')
        expect(html).toContain('2:30')
    })

    it('сохраняет явно пустые поля и не подставляет сырые переводы', async () => {
        const html = await renderEvent(
            eventFixture({
                title: '',
                description: '',
                programme: '',
                speakers: [
                    {
                        sourceId: 'two',
                        position: 0,
                        name: 'Anna',
                        bio: '',
                        bioRu: 'Must not appear',
                        bioEn: null,
                    },
                ],
            }),
        )
        expect(html).not.toContain('Must not appear')
        expect(html).not.toContain('Raw title')
        expect(html).not.toContain('Raw description')
        expect(html).not.toContain('id="event-programme"')
    })

    it('показывает основные сведения при отсутствии необязательного контента', async () => {
        const html = await renderEvent(eventFixture({ programme: null, speakers: [], venue: null }))
        expect(html).toContain('Updated event title')
        expect(html).toContain('Updated event description')
        expect(html).not.toContain('id="event-programme"')
        expect(html).not.toContain('id="event-speakers"')
        expect(html).not.toContain('id="event-venue"')
    })

    it.each([false, true])(
        'снятый 200 скрывает данные и запрещает индексирование (детали: %s)',
        async (withDetails) => {
            const body = {
                schemaVersion: 1,
                status: 'unpublished',
                ...(withDetails
                    ? {
                          event: eventFixture({
                              title: 'PRIVATE SECRET',
                              description: 'PRIVATE DETAILS',
                          }),
                      }
                    : {}),
            }
            vi.mocked(fetch).mockImplementation(async () => Response.json(body))
            const params = Promise.resolve({ id: 'one' })
            const html = renderToStaticMarkup(await EventPage({ params }))
            expect(html).toContain('This event is no longer published')
            expect(html).not.toContain('PRIVATE')
            expect(html).not.toContain('Conference hall')
            expect(html).not.toContain('Register')
            await expect(generateMetadata({ params })).resolves.toStrictEqual({
                robots: { index: false },
            })
        },
    )

    it('прежний 404 сохраняет экран неизвестного события', async () => {
        vi.mocked(fetch).mockImplementation(async () =>
            Response.json({ error: 'event_not_found' }, { status: 404 }),
        )
        const params = Promise.resolve({ id: 'unknown' })
        const html = renderToStaticMarkup(await EventPage({ params }))
        expect(html).toContain('Event not found')
        expect(html).not.toContain('no longer published')
        await expect(generateMetadata({ params })).resolves.toStrictEqual({
            robots: { index: false },
        })
    })

    it('опубликованный ответ доступен для индексирования', async () => {
        vi.mocked(fetch).mockImplementation(async () =>
            Response.json({ schemaVersion: 1, event: eventFixture() }),
        )
        await expect(
            generateMetadata({ params: Promise.resolve({ id: 'one' }) }),
        ).resolves.toStrictEqual({ robots: {} })
    })

    it('показывает локальную ошибку с повтором и ID запроса для некорректной зоны', async () => {
        const html = await renderEvent(eventFixture({ timezone: 'Invalid/Zone' }))
        expect(html).toContain('Could not load the event')
        expect(html).toContain('Retry')
        expect(html).toMatch(/EH-REQ-[\w-]{8}/)
        expect(html).not.toContain('Invalid time zone')
    })
})

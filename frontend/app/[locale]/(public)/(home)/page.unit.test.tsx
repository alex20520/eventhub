import { renderToReadableStream } from 'react-dom/server'
import { describe, expect, it, vi } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import CatalogPage from '@/[locale]/(public)/(home)/page'

vi.mock('next/server', () => ({ connection: async () => undefined }))
vi.mock('#/i18n/locale', () => ({ getLocale: async () => 'en' }))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))

async function renderCatalog(item = eventFixture(), search: Record<string, string> = {}) {
    vi.mocked(fetch).mockResolvedValue(
        Response.json({
            items: [item],
            filters: { cities: [item.city].filter(Boolean), topics: [item.topic].filter(Boolean) },
            pagination: { page: 1, pageSize: 20, totalItems: 1 },
        }),
    )
    const stream = await renderToReadableStream(
        <CatalogPage searchParams={Promise.resolve(search)} />,
    )
    await stream.allReady
    return new Response(stream).text()
}

describe('локализация списка мероприятий', () => {
    it('использует разрешённые API поля и часовой пояс события', async () => {
        const html = await renderCatalog()
        expect(html).toContain('Updated event title')
        expect(html).toContain('Updated event description')
        expect(html).toContain('December 11, 2026')
        expect(html).not.toContain('Raw title')
        expect(html).toContain('/en/events/one')
        expect(fetch).toHaveBeenCalledWith(
            'http://backend.example.test/api/v1/en/events',
            expect.objectContaining({ cache: 'no-store' }),
        )
    })

    it('сохраняет явно пустое описание вместо скрытого перевода', async () => {
        const html = await renderCatalog(eventFixture({ description: '' }))
        expect(html).not.toContain('Raw description')
        expect(html).not.toContain('Updated event description')
    })

    it('передаёт коды и параметры API и сохраняет неизвестный выбор и остальные URL-поля формы', async () => {
        const html = await renderCatalog(eventFixture(), {
            city: 'unknown-city',
            topic: 'frontend',
            query: 'test',
            page: '3',
            page_size: '5',
            date_from: '2026-12-01',
            date_to: '2027-01-01',
            available_only: 'true',
        })
        expect(fetch).toHaveBeenCalledWith(
            expect.stringContaining('city=unknown-city'),
            expect.objectContaining({ cache: 'no-store' }),
        )
        expect(html).toContain('<option value="unknown-city" selected="">unknown-city</option>')
        expect(html).toContain('<option value="frontend" selected="">Frontend</option>')

        expect(html).toContain('type="hidden" name="page_size"')
        expect(html).not.toContain('type="hidden" name="page"')

        expect(html).toMatch(/type="date"[^>]*name="date_from"[^>]*value="2026-12-01"/)
        expect(html).toMatch(/type="date"[^>]*name="date_to"[^>]*value="2027-01-01"/)
        expect(html).toMatch(/type="checkbox"[^>]*name="available_only"[^>]*checked=""/)
        expect(html).toContain('data-catalog-search-row')
        expect(html).toContain('aria-controls="catalog-filter-fields"')
        expect(html).toContain('Moscow · Frontend')
    })

    it('исключает обратный диапазон и неверную страницу из запроса SDK и формы', async () => {
        const html = await renderCatalog(eventFixture(), {
            city: 'moscow',
            date_from: '2026-12-10',
            date_to: '2026-12-01',
            page: '0',
            available_only: 'invalid',
        })
        expect(fetch).toHaveBeenCalledWith(
            'http://backend.example.test/api/v1/en/events?city=moscow',
            expect.objectContaining({ cache: 'no-store' }),
        )
        expect(html).not.toContain('name="date_from"')
        expect(html).not.toContain('name="date_to"')
    })

    it('не отправляет пустые даты и фиктивные коды фильтров', async () => {
        const html = await renderCatalog()
        expect(html).not.toContain('name="date_from"')
        expect(html).not.toContain('name="date_to"')
        expect(html).not.toContain('name="city"')
        expect(html).not.toContain('name="topic"')
    })
})

import { renderToReadableStream } from 'react-dom/server'
import { describe, expect, it, vi } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import AffichePage from '@/affiche/page'

vi.mock('#/i18n/locale', () => ({ getLocale: async () => 'en' }))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))

async function renderCatalog(item = eventFixture()) {
    vi.mocked(fetch).mockResolvedValue(
        Response.json({ items: [item], pagination: { page: 1, pageSize: 20, totalItems: 1 } }),
    )
    const stream = await renderToReadableStream(<AffichePage searchParams={Promise.resolve({})} />)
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
            'http://backend.example.test/api/v1/events?locale=en',
            expect.objectContaining({ cache: 'no-store' }),
        )
    })

    it('сохраняет явно пустое описание вместо скрытого перевода', async () => {
        const html = await renderCatalog(eventFixture({ description: '' }))
        expect(html).not.toContain('Raw description')
        expect(html).not.toContain('Updated event description')
    })
})

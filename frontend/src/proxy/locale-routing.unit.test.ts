import { NextRequest } from 'next/server'
import { describe, expect, it } from 'vitest'

import { chainProxy } from '#/proxy/chain'
import { injectHeaders } from '#/proxy/inject-headers'
import { localeRouting } from '#/proxy/locale-routing'

const route = chainProxy([injectHeaders, localeRouting])

describe('выбор локализованного адреса', () => {
    it.each([
        ['eventhub_locale=ru', 'en', 'ru'],
        ['eventhub:locale=en', 'ru', 'en'],
        ['eventhub_locale=invalid; eventhub:locale=en', 'ru', 'en'],
        ['', 'fr;q=1,en-US;q=0.8,ru;q=0.3', 'en'],
        ['', '', 'ru'],
    ])('выбирает язык %s / %s и сохраняет query', async (cookie, language, locale) => {
        const response = await route(
            new NextRequest('https://eventhub.test/?tag=a&tag=b&page=2', {
                headers: { cookie, 'accept-language': language },
            }),
        )
        expect(response.status).toBe(307)
        expect(response.headers.get('location')).toBe(
            `https://eventhub.test/${locale}?tag=a&tag=b&page=2`,
        )
        expect(response.headers.get('cache-control')).toContain('no-store')
    })

    it('сохраняет вложенный путь записи при добавлении локали', async () => {
        const response = await route(
            new NextRequest('https://eventhub.test/events/one/registration?from=home', {
                headers: { 'accept-language': 'en' },
            }),
        )
        expect(response.headers.get('location')).toBe(
            'https://eventhub.test/en/events/one/registration?from=home',
        )
    })
})

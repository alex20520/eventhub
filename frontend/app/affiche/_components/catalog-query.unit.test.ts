import { describe, expect, it } from 'vitest'

import { catalogHref, catalogValues } from './catalog-query'

describe('параметры URL подборки', () => {
    it('сохраняет локаль, все фильтры и повторяемые дополнительные параметры, сбрасывает страницу', () => {
        const search = {
            query: 'дизайн & web',
            city: 'moscow',
            topic: 'frontend',
            date_from: '2026-12-01',
            date_to: '2026-12-31',
            available_only: 'true',
            page: '3',
            page_size: '5',
            tag: ['one', 'two'],
        }
        const url = new URL(
            catalogHref('/ru/affiche', search, catalogValues(search)),
            'https://example.test',
        )
        expect(url.pathname).toBe('/ru/affiche')
        expect(url.searchParams.has('page')).toBe(false)
        expect(url.searchParams.getAll('tag')).toStrictEqual(['one', 'two'])

        for (const key of [
            'query',
            'city',
            'topic',
            'date_from',
            'date_to',
            'available_only',
            'page_size',
        ] as const) {
            expect(url.searchParams.getAll(key)).toStrictEqual([search[key]])
        }
    })

    it('удаляет очищенные поля, не оставляя дублирующих параметров', () => {
        const search = { city: 'moscow', date_from: '2026-12-01', available_only: 'true' }
        expect(catalogHref('/en/affiche', search, catalogValues({}))).toBe('/en/affiche')
    })

    it('сохраняет страницу в ссылке для превью и не выбирает произвольный повторяемый фильтр', () => {
        const search = { page: '3', city: ['moscow', 'kazan'] }
        expect(catalogHref('/en/affiche', search, catalogValues(search), false)).toBe(
            '/en/affiche?page=3',
        )
    })
})

import { describe, expect, it } from 'vitest'

import {
    catalogHref,
    catalogValues,
    normalizeCatalogSearch,
} from '@/[locale]/(public)/(home)/_components/catalog-query'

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
            catalogHref('/ru', search, catalogValues(search)),
            'https://example.test',
        )
        expect(url.pathname).toBe('/ru')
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
        expect(catalogHref('/en', search, catalogValues({}))).toBe('/en')
    })

    it('сохраняет страницу в ссылке для превью и не выбирает произвольный повторяемый фильтр', () => {
        const search = { page: '3', city: ['moscow', 'kazan'] }
        expect(catalogHref('/en', search, catalogValues(search), false)).toBe('/en?page=3')
    })
})

it('удаляет некорректные границы и параметры API, сохраняя корректные фильтры', () => {
    expect(
        normalizeCatalogSearch({
            query: 'music',
            date_from: '2025-02-29',
            date_to: '2028-02-29',
            page: '1e2',
            page_size: '2147483648',
            available_only: '1',
        }),
    ).toStrictEqual({ query: 'music', date_to: '2028-02-29' })
    expect(
        normalizeCatalogSearch({
            city: 'unknown',
            date_from: '2026-12-31',
            date_to: '2026-01-01',
            page: '002',
        }),
    ).toStrictEqual({ city: 'unknown', page: '2' })
})

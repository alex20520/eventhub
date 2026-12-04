import type { MetadataRoute } from 'next'

import { listEvents } from '@repo/api'
import { connection } from 'next/server'

import { clientEnvironment } from '#/env/client'
import { serverEnvironment } from '#/env/server'
import { locales } from '#/i18n/messages'

export default async function sitemap(): Promise<MetadataRoute.Sitemap> {
    await connection()
    const base = clientEnvironment.NEXT_PUBLIC_FRONT_URL
    const entries: MetadataRoute.Sitemap = locales.map((locale) => ({
        url: new URL(`/${locale}`, base).href,
    }))
    // Идентификаторы опубликованных событий общие для обеих локалей.
    const ids = new Set<string>()

    for (let page = 1; ; page++) {
        const { data } = await listEvents({
            path: { locale: 'ru' },
            query: { page, page_size: 100 },
            baseUrl: serverEnvironment.BACK_INTERNAL_URL,
            cache: 'no-store',
            signal: AbortSignal.timeout(10_000),
        })

        if (!data) {
            throw new Error('Could not load the event sitemap')
        }

        for (const item of data.items) {
            ids.add(item.sourceId)
        }

        if (
            data.items.length === 0 ||
            page * data.pagination.pageSize >= data.pagination.totalItems
        ) {
            break
        }
    }

    for (const id of ids) {
        for (const locale of locales) {
            entries.push({ url: new URL(`/${locale}/events/${encodeURIComponent(id)}`, base).href })
        }
    }
    return entries
}

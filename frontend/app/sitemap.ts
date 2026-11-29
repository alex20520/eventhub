import type { MetadataRoute } from 'next'

import { clientEnvironment } from '#/env/client'
import { locales } from '#/i18n/messages'

export default function sitemap(): MetadataRoute.Sitemap {
    return locales.map((locale) => ({
        changeFrequency: 'yearly',
        lastModified: new Date(),
        priority: 1,
        url: new URL(`/${locale}`, clientEnvironment.NEXT_PUBLIC_FRONT_URL).href,
    }))
}

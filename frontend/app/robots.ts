import type { MetadataRoute } from 'next'

import { clientEnvironment } from '#/env/client'

export default function robots(): MetadataRoute.Robots {
    return {
        sitemap: new URL('/sitemap.xml', clientEnvironment.NEXT_PUBLIC_FRONT_URL).href,
        rules: {
            allow: [
                '/ru$',
                '/en$',
                '/ru?',
                '/en?',
                '/ru/events/',
                '/en/events/',
                '/api/catalog-preview',
                '/sitemap.xml',
                '/_next/static/',
            ],
            disallow: '/',
            userAgent: '*',
        },
    }
}

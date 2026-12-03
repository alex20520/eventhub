import type { ProxyFn } from '#/proxy/chain'

import { NextResponse } from 'next/server'

import { isLocale, localeCookieName } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { preferredLocale } from '#/i18n/preferred-locale'

export const localeRouting: ProxyFn = (request, response) => {
    const { pathname } = request.nextUrl
    const [, prefix] = pathname.split('/')

    if (
        !/^(?:\/|\/auth|\/cabinet(?:\/(?:registrations|registration-groups)\/[^/]+)?|\/registration-groups\/[^/]+\/(?:checkout|result)|\/events\/[^/]+(?:\/registration)?)$/.test(
            pathname,
        )
    ) {
        // A single unknown page name otherwise matches [locale] and Next emits
        // its built-in document when the root layout rejects that locale.
        // Select the global 404 without changing the browser URL or redirecting.
        if (
            !isLocale(prefix) &&
            /^\/[^/.]+$/.test(pathname) &&
            !['_next', 'api', 'images'].includes(prefix ?? '')
        ) {
            const destination = request.nextUrl.clone()
            destination.pathname = '/_not-found/unmatched'
            const requestHeaders = new Headers(request.headers)
            requestHeaders.set('x-url', request.url)
            requestHeaders.delete('x-eventhub-ingress-secret')
            return NextResponse.rewrite(destination, { request: { headers: requestHeaders } })
        }
        return response
    }

    const locale = preferredLocale(
        request.cookies.get(localeCookieName)?.value,
        request.cookies.get('eventhub:locale')?.value,
        request.headers.get('accept-language'),
    )
    const destination = request.nextUrl.clone()
    destination.pathname = localizedPath(pathname, locale)

    return new Response(null, {
        status: 307,
        headers: {
            location: destination.href,
            'cache-control': 'private, no-store',
            vary: 'Cookie, Accept-Language',
        },
    })
}

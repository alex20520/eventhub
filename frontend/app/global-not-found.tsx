import { cookies, headers } from 'next/headers'

import { NotFoundScreen } from '#/components/eventhub/not-found-screen'
import { SiteHeader } from '#/components/eventhub/site-header'
import { SiteFooter } from '#/components/eventhub/site-footer'
import { QueryProvider } from '#/components/providers/query-provider'
import { themeInitScript } from '#/components/eventhub/theme'
import { isLocale, localeCookieName } from '#/i18n/messages'
import { preferredLocale } from '#/i18n/preferred-locale'

import '#/styles/globals.css'

export const instant = false

export default async function GlobalNotFound() {
    const [requestHeaders, store] = await Promise.all([headers(), cookies()])
    // Unmatched URLs have no route params. Only this fallback reads the URL
    // overwritten by proxy, so /ru/missing still wins over English preferences.
    const prefix = /^https?:\/\/[^/]+\/(ru|en)(?=[/?#]|$)/.exec(
        requestHeaders.get('x-url') ?? '',
    )?.[1]
    const locale = isLocale(prefix)
        ? prefix
        : preferredLocale(
              store.get(localeCookieName)?.value,
              store.get('eventhub:locale')?.value,
              requestHeaders.get('accept-language'),
          )
    return (
        <html lang={locale} suppressHydrationWarning>
            <head><script dangerouslySetInnerHTML={{ __html: themeInitScript }} /></head>
            <body className="flex min-h-dvh flex-col bg-background text-foreground antialiased">
                <QueryProvider>
                    <SiteHeader locale={locale} />
                    <main className="flex-1"><NotFoundScreen locale={locale} /></main>
                    <SiteFooter locale={locale} />
                </QueryProvider>
            </body>
        </html>
    )
}

import { cookies, headers } from 'next/headers'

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
        <html lang={locale}>
            <body className="bg-background text-foreground antialiased">
                <main className="eventhub-container grid min-h-dvh content-center gap-4 py-16">
                    <h1 className="font-display text-4xl">404</h1>
                    <p>{locale === 'ru' ? 'Страница не найдена.' : 'Page not found.'}</p>
                    <a className="text-primary underline" href={`/${locale}`}>
                        {locale === 'ru' ? 'На главную' : 'Home'}
                    </a>
                </main>
            </body>
        </html>
    )
}

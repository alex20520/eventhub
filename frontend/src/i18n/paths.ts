import type { Locale } from '#/i18n/messages'

export function localizedPath(path: string, locale: Locale): string {
    const url = new URL(
        path.startsWith('/') && !path.startsWith('//') ? path : '/',
        'http://eventhub.local',
    )
    const pathname = url.pathname.replace(/^\/(?:ru|en)(?=\/|$)/, '')
    return `/${locale}${pathname === '/' ? '' : pathname}${url.search}${url.hash}`
}

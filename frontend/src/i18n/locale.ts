import type { Locale } from '#/i18n/messages'

import { notFound } from 'next/navigation'
import { locale as routeLocale } from 'next/root-params'

import { isLocale } from '#/i18n/messages'

/** Page language always comes from the root route parameter, never preferences. */
export async function getLocale(): Promise<Locale> {
    const locale = await routeLocale()

    if (!isLocale(locale)) {
        notFound()
    }
    return locale
}

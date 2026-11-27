import type { Locale } from '#/i18n/messages'

import { cookies, headers } from 'next/headers'

import { defaultLocale, isLocale, localeCookieName } from '#/i18n/messages'

export async function getLocale(): Promise<Locale> {
    const requestHeaders = await headers()
    // x-url is overwritten by our proxy; a localized link wins over preferences.
    const requestUrl = requestHeaders.get('x-url')
    const segment = requestUrl !== null ? new URL(requestUrl).pathname.split('/')[1] : undefined

    if (isLocale(segment)) {
        return segment
    }

    const store = await cookies()
    const value = store.get(localeCookieName)?.value ?? store.get('eventhub:locale')?.value

    if (isLocale(value)) {
        return value
    }

    const requested = requestHeaders.get('accept-language') ?? ''
    const preferred = requested
        .split(',')
        .map((entry) => {
            const [tag, weight] = entry.trim().split(';')
            return {
                locale: tag?.toLowerCase().split('-')[0],
                weight: weight === undefined ? 1 : Number(weight.trim().replace(/^q=/i, '')),
            }
        })
        .filter(({ weight }) => weight > 0 && weight <= 1)
        .sort((left, right) => right.weight - left.weight)
        .find(({ locale }) => isLocale(locale))?.locale

    return isLocale(preferred) ? preferred : defaultLocale
}

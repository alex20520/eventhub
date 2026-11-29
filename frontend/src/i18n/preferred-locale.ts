import type { Locale } from '#/i18n/messages'

import { defaultLocale, isLocale } from '#/i18n/messages'

/** Preferences select a destination only when the URL has no explicit locale. */
export function preferredLocale(
    cookie: string | undefined,
    legacyCookie: string | undefined,
    acceptLanguage: string | null,
): Locale {
    if (isLocale(cookie)) {
        return cookie
    }

    if (isLocale(legacyCookie)) {
        return legacyCookie
    }

    const preferred = (acceptLanguage ?? '')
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

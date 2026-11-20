import { cookies, headers } from 'next/headers'

import { defaultLocale, isLocale, localeCookieName } from './messages'
import type { Locale } from './messages'

export async function getLocale(): Promise<Locale> {
    const store = await cookies()
    const value = store.get(localeCookieName)?.value ?? store.get('eventhub:locale')?.value

    if (isLocale(value)) {
        return value
    }

    const requestHeaders = await headers()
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

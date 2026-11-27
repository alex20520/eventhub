import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'

export function eventPrice(
    { amountMinor, currency }: { amountMinor: number | string; currency: string | null },
    locale: Locale,
): string {
    const amount = BigInt(amountMinor)

    if (amount === 0n) {
        return getMessages(locale).booking.free
    }

    if (currency === null) {
        throw new Error('Paid event requires a currency')
    }

    const digits =
        new Intl.NumberFormat(locale, { style: 'currency', currency }).resolvedOptions()
            .maximumFractionDigits ?? 2
    const scale = 10n ** BigInt(digits)
    const formatter = new Intl.NumberFormat(locale, {
        style: 'currency',
        currency,
        minimumFractionDigits: amount % scale === 0n ? 0 : digits,
    })
    const fraction = (amount % scale).toString().padStart(digits, '0')
    return formatter
        .formatToParts(amount / scale)
        .map((part) => (part.type === 'fraction' ? fraction : part.value))
        .join('')
}

import type { Locale } from '#/i18n/messages'

export function formatDateTime(date: Date, locale: Locale, timeZone: string): string {
    return new Intl.DateTimeFormat(locale, {
        dateStyle: 'long',
        timeStyle: 'short',
        timeZone,
    }).format(date)
}

export function formatDate(date: Date, locale: Locale, timeZone: string): string {
    return new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeZone,
    }).format(date)
}

export function getCalendarDateParts(date: Date, locale: Locale, timeZone: string) {
    const parts = new Intl.DateTimeFormat(locale, {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        timeZone,
    }).formatToParts(date)

    return {
        day: parts.find(({ type }) => type === 'day')?.value,
        month: parts.find(({ type }) => type === 'month')?.value,
        year: parts.find(({ type }) => type === 'year')?.value,
    }
}

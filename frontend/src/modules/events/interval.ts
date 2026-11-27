import type { Locale } from '#/i18n/messages'

export function formatDuration(seconds: number, locale: Locale): string {
    const units = locale === 'ru' ? ['д', 'ч', 'мин', 'с'] : ['d', 'h', 'min', 's']
    let remaining = seconds
    return [86_400, 3600, 60, 1]
        .map((unit, index) => {
            const count = Math.floor(remaining / unit)
            remaining %= unit
            return count > 0 ? `${count} ${units[index]!}` : null
        })
        .filter((part) => part !== null)
        .join(' ')
}

export function formatEventInterval(
    startsAt: string,
    endsAt: string | null,
    timezone: string,
    locale: Locale,
) {
    const start = new Date(startsAt)
    const clock = new Intl.DateTimeFormat(locale, {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
        timeZone: timezone,
    })

    if (endsAt === null) {
        return { range: clock.format(start), duration: null }
    }

    const end = new Date(endsAt)
    const offset = (date: Date) =>
        new Intl.DateTimeFormat('en', { timeZone: timezone, timeZoneName: 'longOffset' })
            .formatToParts(date)
            .find((part) => part.type === 'timeZoneName')?.value ?? ''
    const date = new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeZone: timezone })
    const changesDay = date.format(start) !== date.format(end)
    const changesOffset = offset(start) !== offset(end)
    const startLabel = `${clock.format(start)}${changesOffset ? ` ${offset(start)}` : ''}`
    const endLabel = `${changesDay ? `${date.format(end)}, ` : ''}${clock.format(end)}${changesOffset ? ` ${offset(end)}` : ''}`
    return {
        range: `${startLabel}\u2013${endLabel}`,
        duration: formatDuration((end.getTime() - start.getTime()) / 1000, locale),
    }
}

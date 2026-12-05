import type { Locale } from '#/i18n/messages'

const zoneAbbreviations: Partial<Record<string, Record<Locale, string>>> = {
    'Asia/Kamchatka': { ru: 'ПМЖ', en: 'PETT' },
    'Asia/Magadan': { ru: 'МГД', en: 'MAGT' },
    'Asia/Vladivostok': { ru: 'ВЛД', en: 'VLAT' },
    'Asia/Yakutsk': { ru: 'ЯКТ', en: 'YAKT' },
    'Asia/Irkutsk': { ru: 'ИРК', en: 'IRKT' },
    'Asia/Krasnoyarsk': { ru: 'КРА', en: 'KRAT' },
    'Asia/Omsk': { ru: 'ОМС', en: 'OMST' },
    'Asia/Yekaterinburg': { ru: 'ЕКБ', en: 'YEKT' },
    'Europe/Samara': { ru: 'СМР', en: 'SAMT' },
    'Europe/Moscow': { ru: 'МСК', en: 'MSK' },
    'Europe/Volgograd': { ru: 'МСК', en: 'MSK' },
    'Europe/Kaliningrad': { ru: 'КЛН', en: 'KALT' },
}

export function formatUtcOffset(timeZone: string, date: Date): string {
    const parts = new Intl.DateTimeFormat('ru-RU', {
        timeZone,
        timeZoneName: 'shortOffset',
    }).formatToParts(date)
    const offset = parts.find(({ type }) => type === 'timeZoneName')?.value ?? 'GMT+0'

    return offset.replace('GMT', 'UTC').replace(' ', '')
}

/**
 * Human-readable event timezone per the EventHub v3 design system (§8): «МСК (UTC+3)» for known
 * Russian zones, «UTC±N» for anything else.
 */
export function formatTimezoneLabel(timeZone: string, date: Date, locale: Locale = 'ru'): string {
    const abbr = zoneAbbreviations[timeZone]?.[locale]

    if (abbr !== undefined) {
        return `${abbr} (${formatUtcOffset(timeZone, date)})`
    }

    return formatUtcOffset(timeZone, date)
}

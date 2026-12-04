import type { MyRegistrationEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'

export function cabinetEventFields(event: MyRegistrationEvent, locale: Locale) {
    const labels = getMessages(locale).cabinet.eventDetails

    const format = (value: string) => {
        const date = new Date(value)
        return `${formatDateTime(date, locale, event.timezone)} · ${formatTimezoneLabel(event.timezone, date, locale)}`
    }

    return [
        { label: labels.startsAt, value: format(event.startsAt) },
        ...(event.endsAt === null ? [] : [{ label: labels.endsAt, value: format(event.endsAt) }]),
        { label: labels.timezone, value: event.timezone },
    ]
}

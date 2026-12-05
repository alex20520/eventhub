import type { RegistrationHistoryPage } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { getHistoryMessages } from '#/modules/management/history-messages'

export function historyFacts(snapshot: RegistrationHistoryPage, locale: Locale) {
    const labels = getHistoryMessages(locale)
    const messages = getMessages(locale)
    const time = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'medium',
        timeZone: snapshot.registration.event.timezone,
    })
    const format = (value: string) => time.format(new Date(value))
    const statusLabels = {
        registration: messages.management.statuses,
        payment: messages.management.paymentStates,
        refund: messages.cabinet.cancellationResult.refundStatuses,
    }
    return snapshot.timeline.map((fact) => {
        const statuses: Readonly<Record<string, string>> = statusLabels[fact.kind]
        const from =
            fact.fromStatus === null ? '' : `${statuses[fact.fromStatus] ?? fact.fromStatus} → `
        const details = [
            `${labels.actor}: ${fact.actorId ?? labels.system}`,
            `${labels.operation}: ${fact.operationId}`,
        ]

        if (fact.capturedAt !== null) {
            details.push(`${labels.capture}: ${format(fact.capturedAt)}`)
        }

        if (fact.receivedAt !== null) {
            details.push(`${labels.received}: ${format(fact.receivedAt)}`)
        }

        if (fact.amountMinor !== null && snapshot.registration.currency !== null) {
            details.push(
                `${labels.amount}: ${eventPrice({ amountMinor: fact.amountMinor, currency: snapshot.registration.currency }, locale)}`,
            )
        }

        if (fact.reason !== null) {
            details.push(`${labels.reason}: ${fact.reason}`)
        }
        return {
            id: fact.historyId,
            dateTime: fact.occurredAt,
            time: format(fact.occurredAt),
            title: `${labels.kinds[fact.kind]} · ${from}${statuses[fact.toStatus] ?? fact.toStatus}`,
            description: details.join(' · '),
        }
    })
}

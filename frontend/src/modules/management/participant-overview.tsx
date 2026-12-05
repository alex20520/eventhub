import type { ManagementParticipants } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { ManagementMetrics } from '#/modules/management/metrics'

export function ParticipantOverview({
    data,
    locale,
}: {
    data: ManagementParticipants
    locale: Locale
}) {
    const labels = getMessages(locale).management
    const { event, pagination } = data
    const metrics = [
        [labels.occupiedSeats, event.occupiedSeats],
        [labels.capacity, event.capacity],
        [labels.available, event.availability.availableSeats],
        [labels.matchingParticipants, pagination.totalItems],
    ] as const

    return <ManagementMetrics locale={locale} metrics={metrics} />
}

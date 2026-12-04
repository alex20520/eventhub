import type { ManagementEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'

export function ManagementCapacityWarning({
    bitrixAdminUrl,
    event,
    locale,
}: {
    bitrixAdminUrl?: string
    event: ManagementEvent
    locale: Locale
}) {
    const labels = getMessages(locale).management

    if (!event.warning) {
        return null
    }
    return (
        <p>
            {labels.conflict} ({event.warning.occupiedSeats} / {event.warning.capacity}).{' '}
            {labels.available}: {event.availability.availableSeats}.{' '}
            {bitrixAdminUrl !== undefined && bitrixAdminUrl !== '' && (
                <a href={bitrixAdminUrl} referrerPolicy="no-referrer" className="underline">
                    {labels.openBitrix}
                </a>
            )}
        </p>
    )
}

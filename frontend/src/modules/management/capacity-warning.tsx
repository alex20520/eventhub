import type { EmployeeOccupancySummary, ManagementEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { TypographyPreset } from '@repo/core/typography'

import { getMessages } from '#/i18n/messages'

type Props = {
    bitrixAdminUrl?: string
    locale: Locale
} & (
    | { event: ManagementEvent; summary?: never }
    | { event?: never; summary: EmployeeOccupancySummary }
)

export function ManagementCapacityWarning({ bitrixAdminUrl, event, locale, summary }: Props) {
    const labels = getMessages(locale).management
    const warning = event?.warning ?? (summary?.capacityConflict ? summary : null)
    const availableSeats = event ? event.availability.availableSeats : summary.availableSeats
    const number = new Intl.NumberFormat(locale)

    if (!warning) {
        return null
    }
    return (
        <TypographyPreset as="p" preset="body" className="wrap-anywhere">
            {labels.conflict} ({number.format(warning.occupiedSeats)} /{' '}
            {number.format(warning.capacity)}). {labels.available}: {number.format(availableSeats)}.{' '}
            {labels.capacityPreserved}{' '}
            {bitrixAdminUrl !== undefined && bitrixAdminUrl !== '' && (
                <a
                    href={bitrixAdminUrl}
                    target="_blank"
                    rel="noopener noreferrer"
                    referrerPolicy="no-referrer"
                    className="underline"
                >
                    {labels.openBitrix}
                </a>
            )}
        </TypographyPreset>
    )
}

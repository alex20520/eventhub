import type { ManagementEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { occupancySummaryHref } from '#/modules/management/occupancy-summary-href'

export function OccupancySummaryLink({
    className,
    event,
    locale,
}: {
    className?: string
    event: ManagementEvent
    locale: Locale
}) {
    if (!event.features.occupancySummaryAvailable) {
        return null
    }

    return (
        <div className={className}>
            <Link
                prefetch={false}
                href={occupancySummaryHref(locale, event.eventId)}
                className={buttonVariants({ variant: 'outline', size: 'default' })}
            >
                {getMessages(locale).management.occupancySummary}
            </Link>
        </div>
    )
}

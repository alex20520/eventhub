import type { Locale } from '#/i18n/messages'

import { localizedPath } from '#/i18n/paths'

export function occupancySummaryHref(locale: Locale, eventId: string) {
    return localizedPath(
        `/management/events/${encodeURIComponent(eventId)}/occupancy-summary`,
        locale,
    )
}

import type { Locale } from '#/i18n/messages'

import { eventBookingSnapshotSchema } from '#/modules/events/booking-availability'

export async function readEventBooking(
    eventId: string,
    locale: Locale,
    owner: string | null,
    signal: AbortSignal,
) {
    const response = await fetch(
        `/api/events/${encodeURIComponent(eventId)}/booking?locale=${locale}`,
        {
            headers: { 'x-participant-owner-id': owner ?? 'guest' },
            cache: 'no-store',
            signal,
        },
    )

    if (!response.ok) {
        throw new Error('booking_unavailable')
    }

    return eventBookingSnapshotSchema.parse(await response.json())
}

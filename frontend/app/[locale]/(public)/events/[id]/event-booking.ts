import type { EventAvailability } from '@repo/api'

import type { BookingAvailability } from '@/[locale]/(public)/events/[id]/_components/booking-panel'

export function bookingAvailability(
    availability: EventAvailability,
    free: boolean,
): BookingAvailability {
    if (availability.reason === 'registration_not_open') {
        return 'scheduled'
    }

    if (availability.reason === 'no_seats') {
        return 'soldOut'
    }

    if (!availability.canRegister) {
        return 'closed'
    }
    return free ? 'free' : 'open'
}

'use client'

import type { BookingPanelProps } from '@/[locale]/(public)/events/[id]/_components/booking-panel'

import {
    BookingPanel,
    MobileBookingBar,
} from '@/[locale]/(public)/events/[id]/_components/booking-panel'
import { useOwnEventBooking } from '@/[locale]/(public)/events/[id]/_components/use-own-event-booking'
import { bookingAvailability } from '@/[locale]/(public)/events/[id]/event-booking'

export function EventBooking({ eventId, ...booking }: BookingPanelProps & { eventId: string }) {
    const { availability, ownBooking } = useOwnEventBooking(eventId, booking.locale ?? 'ru')
    const live =
        availability === null
            ? booking
            : {
                  ...booking,
                  availability: bookingAvailability(availability.availability, availability.free),
                  available: availability.availability.availableSeats,
                  capacity: availability.capacity,
              }
    const canRegister = live.availability === 'open' || live.availability === 'free'
    const hasOwnSeat = ownBooking.status === 'confirmed' || ownBooking.status === 'pending_payment'
    const props = { ...live, ownBooking, availabilityFresh: availability !== null }
    return (
        <>
            <div className={canRegister || hasOwnSeat ? `
                hidden
                md:block
            ` : 'block'}>
                <BookingPanel {...props} />
            </div>
            <div className="md:hidden">
                <MobileBookingBar {...props} />
            </div>
        </>
    )
}

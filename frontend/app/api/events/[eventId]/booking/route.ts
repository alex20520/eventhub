import { NextResponse } from 'next/server'
import { z } from 'zod'

import { readEventAvailability } from '#/server/event-availability'
import { readPersonalBooking } from '#/server/event-booking'
import { privateHeaders } from '#/server/participant-http'

export async function GET(request: Request, { params }: { params: Promise<{ eventId: string }> }) {
    const locale = new URL(request.url).searchParams.get('locale')
    const expected = request.headers.get('x-participant-owner-id')

    if (
        (locale !== 'en' && locale !== 'ru') ||
        (expected !== 'guest' && !z.uuid().safeParse(expected).success)
    ) {
        return NextResponse.json(
            { error: 'invalid_booking_request' },
            { status: 422, headers: privateHeaders },
        )
    }

    const { eventId } = await params
    const [availability, own] = await Promise.all([
        readEventAvailability(eventId, locale).catch(() => null),
        readPersonalBooking(eventId, expected === 'guest' ? null : expected),
    ])
    return NextResponse.json({ availability, own }, { headers: privateHeaders })
}

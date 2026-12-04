import { NextResponse } from 'next/server'

import { readEventAvailability } from '#/server/event-availability'

const headers = { 'Cache-Control': 'no-store' }

export async function GET(request: Request, { params }: { params: Promise<{ eventId: string }> }) {
    const locale = new URL(request.url).searchParams.get('locale')

    if (locale !== 'en' && locale !== 'ru') {
        return NextResponse.json({ error: 'invalid_locale' }, { status: 422, headers })
    }

    try {
        const { eventId } = await params
        return NextResponse.json(await readEventAvailability(eventId, locale), { headers })
    } catch {
        return NextResponse.json({ error: 'event_unavailable' }, { status: 502, headers })
    }
}

import { getEvent } from '@repo/api'
import { NextResponse } from 'next/server'

import { serverEnvironment } from '#/env/server'
import { eventResponseSchema } from '@/[locale]/(public)/events/[id]/event-response'

const headers = { 'Cache-Control': 'no-store' }

export async function GET(request: Request, { params }: { params: Promise<{ eventId: string }> }) {
    const locale = new URL(request.url).searchParams.get('locale')

    if (locale !== 'en' && locale !== 'ru') {
        return NextResponse.json({ error: 'invalid_locale' }, { status: 422, headers })
    }

    try {
        const { eventId } = await params
        const result = await getEvent({
            path: { locale, sourceId: eventId },
            baseUrl: serverEnvironment.BACK_INTERNAL_URL,
            cache: 'no-store',
            signal: AbortSignal.timeout(10_000),
            validator: { response: eventResponseSchema },
        })

        if (
            result.response?.status !== 200 ||
            result.error !== undefined ||
            result.data === undefined
        ) {
            throw new Error('event_unavailable')
        }

        const data = eventResponseSchema.parse(result.data)

        if (data.status === 'unpublished') {
            throw new Error('event_unpublished')
        }
        return NextResponse.json(
            {
                availability: data.event.availability,
                capacity: data.event.capacity,
                free: BigInt(data.event.amountMinor) === 0n,
            },
            { headers },
        )
    } catch {
        return NextResponse.json({ error: 'event_unavailable' }, { status: 502, headers })
    }
}

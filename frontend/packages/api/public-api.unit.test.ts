import type { EventResponse, EventUnpublished, getEvent } from '@repo/api'

import { getEvent as readEvent } from '@repo/api'
import { createClient } from '@repo/api/client'
import * as allure from 'allure-js-commons'
import { expect, expectTypeOf, it } from 'vitest'

it('публикует EventHub getEvent с типизированным успешным результатом', async () => {
    await allure.labels(
        { name: 'layer', value: 'Unit-front' },
        { name: 'feature', value: 'API codegen' },
        { name: 'story', value: 'Статический контракт публичного SDK' },
        { name: 'severity', value: 'normal' },
    )
    const event: EventResponse = {
        schemaVersion: 1,
        event: {
            sourceId: 'one',
            title: 'Event',
            description: '',
            programmeItems: null,
            body: '',
            city: null,
            topic: null,
            endsAt: null,
            venue: null,
            amountMinor: 0,
            currency: null,
            registrationOpensAt: null,
            startsAt: '2026-11-20T12:00:00+03:00',
            timezone: 'Europe/Moscow',
            capacity: 10,
            availability: {
                availableSeats: 10,
                canRegister: true,
                reason: null,
                calculatedAt: '2026-11-19T12:00:00+03:00',
            },
            speakers: [],
        },
    }
    const client = createClient({ fetch: async () => Response.json(event) })
    const result = await readEvent({
        client,
        path: { locale: 'ru', sourceId: 'one' },
        throwOnError: true,
    })

    expectTypeOf(result.data).toEqualTypeOf<EventResponse | EventUnpublished>()

    if ('event' in result.data) {
        expectTypeOf(result.data).toEqualTypeOf<EventResponse>()
    } else {
        expectTypeOf(result.data).toEqualTypeOf<EventUnpublished>()
    }

    expectTypeOf(result.error).toEqualTypeOf<undefined>()

    type EventResult = Awaited<ReturnType<typeof getEvent<true>>>

    expectTypeOf<EventResult['data']>().toEqualTypeOf<EventResponse | EventUnpublished>()
    expect(result.data).toStrictEqual(event)
})

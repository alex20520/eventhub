import { QueryClient } from '@tanstack/react-query'
import { expect, it } from 'vitest'

import {
    invalidateRegistrationQueries,
    participantKeys,
} from '#/modules/participant-session/query-keys'

it('отбрасывает запоздалый GET места и помечает список и группу только текущего владельца', async () => {
    const client = new QueryClient()
    const place = participantKeys.detail('author', 'place', 'ru', 'seat')
    const group = participantKeys.detail('author', 'event', 'ru', 'group')
    const list = participantKeys.list('author', 'ru', 'current', 1)
    const foreign = participantKeys.list('guest', 'ru', 'current', 1)

    for (const key of [place, group, list, foreign]) {
        client.setQueryData(key, 'confirmed')
    }

    const early = Promise.withResolvers<string>()
    const read = client
        .query({ queryKey: place, queryFn: async () => early.promise })
        .catch(() => undefined)
    await invalidateRegistrationQueries(client, 'author', 'group', undefined, 'seat')

    for (const key of [place, group, list]) {
        expect(client.getQueryState(key)?.isInvalidated).toBe(true)
    }

    expect(client.getQueryState(foreign)?.isInvalidated).toBe(false)
    await client.query({ queryKey: place, queryFn: async () => 'cancelled' })
    early.resolve('confirmed')
    await read
    expect(client.getQueryData(place)).toBe('cancelled')
    client.clear()
})

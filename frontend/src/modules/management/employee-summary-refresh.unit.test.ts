import type { EmployeeOccupancySummary } from '@repo/api'

import type { EmployeeSummarySnapshot } from '#/modules/management/employee-summary-refresh'

import { QueryClient, QueryObserver } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'

import { employeeSummaryOptions } from '#/modules/management/employee-summary-refresh'
import { participantKeys } from '#/modules/participant-session/query-keys'

const snapshot: EmployeeOccupancySummary = {
    eventId: 'event-a',
    capacity: 10,
    confirmedSeats: 2,
    heldSeats: 1,
    occupiedSeats: 3,
    availableSeats: 7,
    capacityConflict: false,
    calculatedAt: '2026-12-05T12:00:00Z',
}
const clients: QueryClient[] = []

function setup(owner = 'owner-a', eventId = snapshot.eventId) {
    const client = new QueryClient()
    clients.push(client)
    const session = {
        ownerUserId: owner,
        runProtected: vi.fn(async (_owner: string, operation: () => Promise<Response>) =>
            operation(),
        ),
    }
    const options = employeeSummaryOptions(session, eventId, client)
    client.setQueryData<EmployeeSummarySnapshot>(options.queryKey, () => ({ ...snapshot, eventId }))
    const observer = new QueryObserver(client, options)
    const unsubscribe = observer.subscribe(() => {})
    return { client, observer, options, session, unsubscribe }
}

afterEach(() => {
    for (const client of clients.splice(0)) {
        client.clear()
    }

    vi.useRealTimers()
})

it('после обновления не запускает периодический опрос', async () => {
    vi.useFakeTimers()
    const fetch = vi.fn<typeof globalThis.fetch>(async () => Response.json(snapshot))
    vi.stubGlobal('fetch', fetch)
    const { observer } = setup()
    await observer.refetch()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(fetch).toHaveBeenCalledTimes(1)
})

it('ручное обновление и возврат выполняют по одному защищённому GET без команд и опроса участников', async () => {
    const fetch = vi.fn<typeof globalThis.fetch>(async () => Response.json(snapshot))
    vi.stubGlobal('fetch', fetch)
    const { client, observer, session } = setup()
    expect(fetch).not.toHaveBeenCalled()
    await observer.refetch({ cancelRefetch: false })
    expect(fetch).toHaveBeenCalledTimes(1)
    client.getQueryCache().onFocus()
    await vi.waitFor(() => expect(observer.getCurrentResult().isFetching).toBe(false))
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(session.runProtected).toHaveBeenCalledWith('owner-a', expect.any(Function), {
        waitForIdle: true,
    })

    for (const [url, init] of fetch.mock.calls) {
        expect(url).toBe('/api/participant/management-events/event-a/occupancy-summary')
        expect(init).toMatchObject({ method: 'GET', cache: 'no-store', credentials: 'same-origin' })
        expect(init?.headers).toStrictEqual({ 'x-participant-owner-id': 'owner-a' })
    }
})

it('совпавшие focus и ручное обновление используют одно незавершённое чтение', async () => {
    const pending = Promise.withResolvers<Response>()
    const fetch = vi.fn<typeof globalThis.fetch>(async () => pending.promise)
    vi.stubGlobal('fetch', fetch)
    const { client, observer } = setup()
    const first = observer.refetch({ cancelRefetch: false })
    client.getQueryCache().onFocus()
    const second = observer.refetch({ cancelRefetch: false })
    pending.resolve(Response.json(snapshot))
    await Promise.all([first, second])
    expect(fetch).toHaveBeenCalledTimes(1)
})

it.each(['event', 'owner'] as const)(
    'отбрасывает запоздалый результат после смены %s',
    async (change) => {
        const pending = Promise.withResolvers<Response>()
        const fetch = vi
            .fn<typeof globalThis.fetch>()
            .mockReturnValueOnce(pending.promise)
            .mockResolvedValue(
                Response.json({
                    ...snapshot,
                    eventId: change === 'event' ? 'event-b' : 'event-a',
                    occupiedSeats: 9,
                }),
            )
        vi.stubGlobal('fetch', fetch)
        const { client, observer, options, session } = setup()
        const previous = observer.refetch()
        const next = employeeSummaryOptions(
            { ...session, ownerUserId: change === 'owner' ? 'owner-b' : 'owner-a' },
            change === 'event' ? 'event-b' : 'event-a',
            client,
        )
        observer.setOptions(next)
        await observer.refetch({ cancelRefetch: false })
        pending.resolve(Response.json({ ...snapshot, occupiedSeats: 100 }))
        await previous
        expect(observer.getCurrentResult().data).toMatchObject({ occupiedSeats: 9 })
        expect(client.getQueryData(next.queryKey)).toMatchObject({ occupiedSeats: 9 })
        expect(client.getQueryData(options.queryKey)).not.toMatchObject({ occupiedSeats: 100 })
        expect(fetch.mock.calls[0]?.[1]?.signal?.aborted).toBe(true)
    },
)

it('новое чтение не подменяется прежним ответом после отмены запроса', async () => {
    const pending = Promise.withResolvers<Response>()
    const fetch = vi
        .fn<typeof globalThis.fetch>()
        .mockReturnValueOnce(pending.promise)
        .mockResolvedValue(Response.json({ ...snapshot, occupiedSeats: 8 }))
    vi.stubGlobal('fetch', fetch)
    const { observer } = setup()
    const first = observer.refetch()
    await observer.refetch()
    pending.resolve(Response.json({ ...snapshot, occupiedSeats: 99 }))
    await first
    expect(observer.getCurrentResult().data).toMatchObject({ occupiedSeats: 8 })
})

it.each([
    [401, 'unauthorized', 'unauthorized'],
    [403, 'feature_access_denied', 'feature_access_denied'],
    [404, 'feature_not_available', 'feature_not_available'],
    [404, 'event_not_found', 'event_not_found'],
] as const)(
    'после %s %s убирает снимок и hint, сохраняя обычные данные и предупреждение',
    async (status, code, result) => {
        const fetch = vi.fn<typeof globalThis.fetch>(async () =>
            Response.json({ error: { code } }, { status }),
        )
        vi.stubGlobal('fetch', fetch)
        const { client, observer, options } = setup()
        const key = participantKeys.managementParticipants(
            'owner-a',
            'organizer',
            'ru',
            'event-a',
            1,
            'confirmed',
        )
        const event = {
            eventId: 'event-a',
            warning: { code: 'capacity_conflict' },
            features: { occupancySummaryAvailable: true },
        }
        const participants = {
            event,
            items: [{ participantName: 'Анна' }],
            pagination: { totalItems: 1 },
        }
        client.setQueryData(key, participants)
        const eventsKey = participantKeys.managementEvents('owner-a', 'organizer', 'ru', 1)
        client.setQueryData(eventsKey, { items: [event, { ...event, eventId: 'event-b' }] })
        const otherOwner = participantKeys.managementEvents('owner-b', 'admin', 'ru', 1)
        client.setQueryData(otherOwner, { items: [event] })
        await observer.refetch()
        expect(client.getQueryData(options.queryKey)).toBe(result)
        expect(client.getQueryData(key)).toStrictEqual({
            ...participants,
            event: { ...event, features: { occupancySummaryAvailable: false } },
        })
        expect(client.getQueryData(eventsKey)).toStrictEqual({
            items: [
                { ...event, features: { occupancySummaryAvailable: false } },
                { ...event, eventId: 'event-b' },
            ],
        })
        expect(client.getQueryData(otherOwner)).toStrictEqual({ items: [event] })
        expect(fetch).toHaveBeenCalledTimes(1)
    },
)

it.each(['network', '503', 'invalid', 'wrong-event'])(
    'технический сбой %s оставляет последний снимок с состоянием ошибки',
    async (failure) => {
        const fetch = vi.fn<typeof globalThis.fetch>(async () => {
            if (failure === 'network') {
                throw new TypeError('network')
            }

            if (failure === '503') {
                return new Response(null, { status: 503 })
            }
            return Response.json(failure === 'invalid' ? {} : { ...snapshot, eventId: 'event-b' })
        })
        vi.stubGlobal('fetch', fetch)
        const { observer } = setup()
        const result = await observer.refetch()
        expect(result.isRefetchError).toBe(true)
        expect(result.data).toStrictEqual(snapshot)
        expect(fetch).toHaveBeenCalledTimes(1)
    },
)

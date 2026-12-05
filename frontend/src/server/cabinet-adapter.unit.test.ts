import type {
    CancelRegistrationResponse,
    MyRegistrationGroupResponse,
    MyRegistrationItem,
    MyRegistrationsResponse,
} from '@repo/api'

import { NextRequest } from 'next/server'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { CABINET_PAGE_SIZE } from '#/constants/cabinet'
import { cancelRegistrationAction } from '#/modules/registration/cancellation/action'
import { getParticipantCabinet } from '#/server/cabinet-adapter'
import { participantSessionCookie } from '#/server/participant-session'
import { GET as readEvents } from '@/api/participant/cabinet-events/route'
import { GET as readEventRegistration } from '@/api/participant/event-registrations/[groupId]/route'
import { GET as readOwnEvent } from '@/api/participant/events/[eventId]/registration/route'
import { GET as readEmployeeSummary } from '@/api/participant/management-events/[eventId]/occupancy-summary/route'
import { GET as exportParticipants } from '@/api/participant/management-events/[eventId]/participants/export/route'
import { GET as readParticipants } from '@/api/participant/management-events/[eventId]/participants/route'
import { GET as readCheckout } from '@/api/participant/registration-groups/[groupId]/checkout/route'
import { GET as readPaymentStatus } from '@/api/participant/registration-groups/[groupId]/payment-status/route'
import { GET as readGroup } from '@/api/participant/registration-groups/[groupId]/route'
import { POST as cancel } from '@/api/participant/registrations/[registrationId]/cancellation/route'
import { GET as readPlace } from '@/api/participant/registrations/[registrationId]/route'
import { GET as readList } from '@/api/participant/registrations/route'

vi.mock('server-only', () => ({}))
vi.mock('#/env/client', () => ({
    clientEnvironment: { NEXT_PUBLIC_FRONT_URL: 'https://events.example.test' },
}))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('next/headers', () => ({
    cookies: async () => ({ get: () => ({ value: 'server-component-token' }) }),
    headers: async () =>
        new Headers({
            Origin: 'https://events.example.test',
            'x-eventhub-client-ip': '203.0.113.42',
        }),
}))

const token = 'private-cabinet-token'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const otherOwnerUserId = '019b1000-0000-7000-8000-000000000002'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const idempotencyKey = '019b1000-0000-7000-8000-000000000005'
const sessionUrl = 'http://backend.example.test/api/v1/auth/session'
const identity = {
    user: { id: ownerUserId, email: 'participant@example.test', roles: ['ROLE_PARTICIPANT'] },
    expiresAt: '2099-12-10T12:00:00Z',
}
const place: MyRegistrationItem = {
    registrationId,
    groupId,
    eventId: 'event-42',
    isGroupAuthor: true,
    participant: { name: 'Участник', email: 'participant@example.test' },
    event: {
        title: 'Событие',
        url: '/api/v1/en/events/event-42',
        startsAt: '2099-12-10T12:00:00Z',
        endsAt: null,
        timezone: 'Europe/Moscow',
        published: true,
        lastReschedule: null,
    },
    status: 'confirmed',
    createdAt: '2099-12-01T10:00:00Z',
    holdExpiresAt: null,
    amountMinor: 0,
    currency: null,
    cancellation: null,
    financial: null,
    payment: null,
    refund: null,
    actions: {
        cancel: {
            allowed: true,
            reason: null,
            cutoffAt: '2099-12-10T11:45:00Z',
            financialConsequence: {
                status: 'not_required',
                reason: 'free_seat',
                amountMinor: 0,
                currency: null,
            },
        },
        pay: null,
    },
}
const list: MyRegistrationsResponse = {
    items: [place],
    pagination: { page: 1, pageSize: 20, totalItems: 1 },
}
const group: MyRegistrationGroupResponse = {
    group: {
        groupId,
        eventId: place.eventId,
        isGroupAuthor: true,
        registrationMode: 'group',
        event: place.event,
        amountMinor: 0,
        currency: null,
        holdExpiresAt: null,
        seats: [
            {
                registrationId,
                participant: place.participant,
                status: place.status,
                holdExpiresAt: null,
                amountMinor: 0,
                currency: null,
                cancellation: null,
                financial: null,
                payment: null,
                refund: null,
                actions: place.actions,
            },
        ],
    },
}
const cancelled: CancelRegistrationResponse = {
    cancellation: {
        cancellationId: '019b1000-0000-7000-8000-000000000006',
        registrationId,
        groupId,
        status: 'cancelled',
        cancelledAt: '2099-12-01T11:00:00Z',
        actorId: ownerUserId,
        startsAtAtCancellation: place.event.startsAt,
        refundWindow: 'at_or_before_24h',
    },
    refunds: [],
    financial: { status: 'not_required', reason: 'free_seat', payments: [], refunds: [] },
}

const operations = [
    {
        name: 'список',
        method: 'GET',
        path: '/registrations?locale=en',
        upstream: `/en/me/registrations?page=1&period=current&page_size=${CABINET_PAGE_SIZE}`,
        body: list,
        invoke: readList,
    },
    {
        name: 'место',
        method: 'GET',
        path: `/registrations/${registrationId}?locale=en`,
        upstream: `/en/me/registrations/${registrationId}`,
        body: { registration: place },
        invoke: async (request: NextRequest) =>
            readPlace(request, { params: Promise.resolve({ registrationId }) }),
    },
    {
        name: 'группа',
        method: 'GET',
        path: `/registration-groups/${groupId}?locale=en`,
        upstream: `/en/me/registration-groups/${groupId}`,
        body: group,
        invoke: async (request: NextRequest) =>
            readGroup(request, { params: Promise.resolve({ groupId }) }),
    },
    {
        name: 'отмена',
        method: 'POST',
        path: `/registrations/${registrationId}/cancellation`,
        upstream: `/registrations/${registrationId}/cancellation`,
        body: cancelled,
        invoke: async (request: NextRequest) =>
            cancel(request, { params: Promise.resolve({ registrationId }) }),
    },
    {
        name: 'собственное активное место события',
        method: 'GET',
        path: '/events/event-42/registration',
        upstream: '/me/events/event-42/registration',
        body: {
            registration: { registrationId, groupId, status: 'confirmed', holdExpiresAt: null },
        },
        invoke: async (request: NextRequest) =>
            readOwnEvent(request, { params: Promise.resolve({ eventId: 'event-42' }) }),
    },
    {
        name: 'единая заявка, своё место',
        method: 'GET',
        path: `/event-registrations/${groupId}?locale=en`,
        upstream: `/en/me/event-registrations/${groupId}`,
        body: { registration: place },
        invoke: async (request: NextRequest) =>
            readEventRegistration(request, { params: Promise.resolve({ groupId }) }),
    },
    {
        name: 'единая заявка, группа автора',
        method: 'GET',
        path: `/event-registrations/${groupId}?locale=en`,
        upstream: `/en/me/event-registrations/${groupId}`,
        body: group,
        invoke: async (request: NextRequest) =>
            readEventRegistration(request, { params: Promise.resolve({ groupId }) }),
    },
    {
        name: 'состояние оплаты группы',
        method: 'GET',
        path: `/registration-groups/${groupId}/payment-status`,
        upstream: `/registration-groups/${groupId}/payment-status`,
        body: {
            groupId,
            eventId: 'event-42',
            paymentVersion: 1,
            amountMinor: 0,
            currency: 'RUB',
            holdExpiresAt: '2026-01-01T12:15:00Z',
            seats: [
                {
                    registrationId,
                    status: 'pending_payment',
                    effectiveStatus: 'expired',
                    amountMinor: 1000,
                    currency: 'RUB',
                },
            ],
            payment: null,
            offer: null,
        },
        invoke: async (request: NextRequest) =>
            readPaymentStatus(request, { params: Promise.resolve({ groupId }) }),
    },
]

function makeRequest(operation = operations[0]!, body?: string) {
    return new NextRequest(`http://internal-next:3000/api/participant${operation.path}`, {
        method: operation.method,
        headers: {
            Cookie: `${participantSessionCookie}=${token}; unrelated=secret`,
            Origin: 'https://events.example.test',
            'X-Participant-Owner-Id': ownerUserId,
            'Idempotency-Key': idempotencyKey,
            Authorization: 'Bearer forged-browser-credential',
            Host: 'attacker.example.test',
            Forwarded: 'for=192.0.2.1;host=attacker.example.test',
            'X-Forwarded-For': '192.0.2.1',
        },
        ...(body === undefined ? {} : { body }),
    })
}

function mockBackend(response: Response) {
    vi.mocked(fetch).mockImplementation(async (input) =>
        input === sessionUrl ? Response.json(identity) : response.clone(),
    )
}

function apiError(
    code: string,
    status: number,
    details = {},
    requestId = 'EH-REQ-0123456789abcdef01234567',
) {
    return Response.json(
        { error: { code, message: `${token} private@example.test`, details, requestId } },
        { status },
    )
}

describe('Серверный адаптер кабинета', () => {
    afterEach(() => vi.restoreAllMocks())

    it('обновление сводки проверяет владельца и делает ровно один GET SDK с no-store', async () => {
        const summary = {
            eventId: 'event-42',
            capacity: 2,
            confirmedSeats: 2,
            heldSeats: 1,
            occupiedSeats: 3,
            availableSeats: 0,
            capacityConflict: true,
            calculatedAt: '2026-12-05T12:00:00Z',
        }
        mockBackend(Response.json(summary))
        const response = await readEmployeeSummary(makeRequest(), {
            params: Promise.resolve({ eventId: 'event-42' }),
        })
        expect(response.status).toBe(200)
        expect(response.headers.get('cache-control')).toBe('no-store')
        await expect(response.json()).resolves.toStrictEqual(summary)
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
            sessionUrl,
            'http://backend.example.test/api/v1/events/event-42/occupancy-summary',
        ])

        for (const [, init] of vi.mocked(fetch).mock.calls) {
            expect(init).toMatchObject({ method: 'GET', cache: 'no-store', credentials: 'omit' })
            expect(new Headers(init?.headers).get('authorization')).toBe(`Bearer ${token}`)
        }
    })

    it.each([
        [401, 'unauthorized', 'unauthorized'],
        [403, 'feature_access_denied', 'feature_access_denied'],
        [404, 'feature_not_available', 'feature_not_available'],
        [404, 'event_not_found', 'event_not_found'],
        [503, 'unavailable', 'cabinet_unavailable'],
    ] as const)(
        'обновление сводки сохраняет безопасную причину %s %s',
        async (status, code, expectedCode) => {
            mockBackend(apiError(code, status))
            const response = await readEmployeeSummary(makeRequest(), {
                params: Promise.resolve({ eventId: 'event-42' }),
            })
            expect(response.status).toBe(status === 503 ? 502 : status)
            expect(response.headers.get('cache-control')).toBe('no-store')
            await expect(response.json()).resolves.toMatchObject({ error: { code: expectedCode } })
            expect(fetch).toHaveBeenCalledTimes(2)
        },
    )

    it('обновление сводки отклоняет прежнего владельца до бизнес-чтения', async () => {
        vi.mocked(fetch).mockResolvedValue(
            Response.json({ ...identity, user: { ...identity.user, id: otherOwnerUserId } }),
        )
        const response = await readEmployeeSummary(makeRequest(), {
            params: Promise.resolve({ eventId: 'event-42' }),
        })
        expect(response.status).toBe(409)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'session_context_changed' },
        })
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([sessionUrl])
    })

    it('читает сводку через generated SDK с общей сессией администратора-сотрудника без роли организатора', async () => {
        const summary = {
            eventId: 'event-42',
            capacity: 10,
            confirmedSeats: 2,
            heldSeats: 1,
            occupiedSeats: 3,
            availableSeats: 7,
            capacityConflict: false,
            calculatedAt: '2026-12-05T12:00:00Z',
        }
        vi.mocked(fetch).mockImplementation(async (input) =>
            Response.json(
                input === sessionUrl
                    ? {
                          ...identity,
                          user: { ...identity.user, roles: ['ROLE_ADMIN', 'ROLE_EMPLOYEE'] },
                      }
                    : summary,
            ),
        )
        const cabinet = await getParticipantCabinet()
        const result = await cabinet.getEmployeeOccupancySummary('event-42')
        expect(result.data).toStrictEqual(summary)
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
            sessionUrl,
            'http://backend.example.test/api/v1/events/event-42/occupancy-summary',
        ])

        for (const [, init] of vi.mocked(fetch).mock.calls) {
            expect(init).toMatchObject({
                cache: 'no-store',
                credentials: 'omit',
                redirect: 'error',
            })
            expect(new Headers(init?.headers).get('authorization')).toBe(
                'Bearer server-component-token',
            )
        }
    })

    it.each(['admin', 'organizer'])(
        'передаёт поток CSV %s без чтения тела и постраничных параметров',
        async (scope) => {
            const stream = new TransformStream<Uint8Array>()
            const disposition = `attachment; filename="participants-${groupId}.csv"`
            vi.mocked(fetch).mockImplementation(async (input) =>
                input === sessionUrl
                    ? Response.json(identity)
                    : new Response(stream.readable, {
                          headers: {
                              'Content-Type': 'text/csv',
                              'Content-Disposition': disposition,
                              'Content-Length': '4',
                              'X-Private': token,
                          },
                      }),
            )
            const request = new NextRequest(
                `http://internal-next:3000/export?scope=${scope}&status=expired`,
                { headers: makeRequest().headers },
            )
            const result = await exportParticipants(request, {
                params: Promise.resolve({ eventId: '23' }),
            })
            expect(result.status).toBe(200)
            expect(result.headers.get('content-disposition')).toBe(disposition)
            expect(result.headers.get('x-export-bytes')).toBe('4')
            expect(result.headers.get('content-length')).toBe('4')
            expect(result.headers.has('x-private')).toBe(false)
            expect(result.headers.get('cache-control')).toBe('no-store')
            expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
                sessionUrl,
                `http://backend.example.test/api/v1/${scope}/events/23/participants/export?status=expired`,
            ])
            const writer = stream.writable.getWriter()
            const reading = result.arrayBuffer()
            await writer.write(Uint8Array.from([0xc3, 0xa9, 13, 10]))
            await writer.close()
            expect(new Uint8Array(await reading)).toStrictEqual(
                Uint8Array.from([0xc3, 0xa9, 13, 10]),
            )
        },
    )

    it.each(['admin', 'organizer'])(
        'список участников %s использует фиксированный метод и сохраняет 404',
        async (scope) => {
            mockBackend(apiError('event_not_found', 404))
            const original = makeRequest()
            const request = new NextRequest(
                `http://internal-next:3000/api/participant/management-events/23/participants?locale=en&scope=${scope}&page=2&status=all`,
                { headers: original.headers },
            )
            const result = await readParticipants(request, {
                params: Promise.resolve({ eventId: '23' }),
            })
            expect(result.status).toBe(404)
            expect(result.headers.get('cache-control')).toContain('no-store')
            const [url, options] = vi.mocked(fetch).mock.calls.at(-1)!
            expect(url).toBe(
                `http://backend.example.test/api/v1/${scope}/events/23/participants?locale=en&page=2&page_size=20&status=all`,
            )
            expect(options?.cache).toBe('no-store')
            await expect(result.text()).resolves.not.toContain(token)
        },
    )

    it('checkout отклоняет несовпадающего владельца до чтения состава и оплаты', async () => {
        mockBackend(Response.json(group))
        const request = makeRequest()
        request.headers.set('X-Participant-Owner-Id', otherOwnerUserId)
        const result = await readCheckout(request, { params: Promise.resolve({ groupId }) })
        expect(result.status).toBe(409)
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([sessionUrl])
    })

    it('серверная отмена использует сессию из cookie и переданный ключ повтора', async () => {
        mockBackend(Response.json(cancelled))
        const result = await cancelRegistrationAction(registrationId, idempotencyKey, ownerUserId)
        expect(result.status).toBe(200)
        expect(result).toMatchObject({ kind: 'accepted', data: cancelled })
        const headers = new Headers(vi.mocked(fetch).mock.calls.at(-1)?.[1]?.headers)
        expect(headers.get('Authorization')).toBe('Bearer server-component-token')
        expect(headers.get('Idempotency-Key')).toBe(idempotencyKey)
        const [url, options] = vi.mocked(fetch).mock.calls.at(-1)!
        expect(url).toBe(
            `http://backend.example.test/api/v1/registrations/${registrationId}/cancellation`,
        )
        expect(options?.method).toBe('POST')
        expect(options?.body).toBeUndefined()
        expect(options?.cache).toBe('no-store')
    })

    it('серверная отмена проверяет владельца до мутации', async () => {
        mockBackend(Response.json(cancelled))
        const result = await cancelRegistrationAction(
            registrationId,
            idempotencyKey,
            otherOwnerUserId,
        )
        expect(result.status).toBe(409)
        expect(result).toMatchObject({
            kind: 'rejected',
            error: { code: 'session_context_changed' },
        })
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([sessionUrl])
    })

    it('передаёт страницу и период API и сохраняет серверные карточки, группы и счётчики', async () => {
        const data = {
            items: [place],
            groups: { [groupId]: [place, { ...place, registrationId: otherOwnerUserId }] },
            pagination: { page: 2, pageSize: CABINET_PAGE_SIZE, totalItems: 25 },
            counts: { current: 25, past: 3, cancelled: 25 },
            profile: { name: 'Участник', email: identity.user.email },
        }
        mockBackend(Response.json(data, { headers: { Date: 'Tue, 01 Jan 2030 12:00:00 GMT' } }))
        const request = new NextRequest(
            'http://internal-next:3000/api/participant/cabinet-events?locale=ru&period=cancelled&page=2',
            {
                headers: {
                    Cookie: `${participantSessionCookie}=${token}`,
                    'X-Participant-Owner-Id': ownerUserId,
                },
            },
        )
        const result = await readEvents(request)
        expect(result.status).toBe(200)
        expect(result.headers.get('cache-control')).toBe('no-store')
        await expect(result.json()).resolves.toStrictEqual(data)
        const requestCall = vi.mocked(fetch).mock.calls.at(-1)
        expect(requestCall?.[0]).toBe(
            `http://backend.example.test/api/v1/ru/me/cabinet-events?period=cancelled&page=2&page_size=${CABINET_PAGE_SIZE}`,
        )
        expect(new Headers(requestCall?.[1]?.headers).get('Authorization')).toBe(`Bearer ${token}`)
        expect(requestCall?.[1]?.cache).toBe('no-store')
    })

    it('отклоняет чужой owner до запроса страницы карточек', async () => {
        mockBackend(Response.json(list))
        const request = new NextRequest(
            'http://internal-next:3000/api/participant/cabinet-events?locale=ru',
            {
                headers: {
                    Cookie: `${participantSessionCookie}=${token}`,
                    'X-Participant-Owner-Id': otherOwnerUserId,
                },
            },
        )
        const result = await readEvents(request)
        expect(result.status).toBe(409)
        expect(fetch).toHaveBeenCalledTimes(1)
    })

    it.each([
        'locale=de',
        'locale=ru&period=all',
        'locale=ru&period=current&period=past',
        'locale=ru&page=0',
        'locale=ru&page=01',
        'locale=ru&page=1e2',
        'locale=ru&page=2147483648',
        'locale=ru&page=1&page=2',
    ])('отклоняет неверный запрос карточек %s до API', async (query) => {
        const request = makeRequest({ ...operations[0]!, path: `/cabinet-events?${query}` })
        const result = await readEvents(request)
        expect(result.status).toBe(422)
        expect(fetch).not.toHaveBeenCalled()
    })

    it('отклоняет устаревший ответ со списком мест без серверных групп и счётчиков', async () => {
        mockBackend(Response.json(list))
        const result = await readEvents(
            makeRequest({ ...operations[0]!, path: '/cabinet-events?locale=ru' }),
        )
        expect(result.status).toBe(502)
        await expect(result.json()).resolves.toStrictEqual({
            error: { code: 'cabinet_unavailable' },
        })
    })

    it('передаёт серверное время для отсчёта срока брони', async () => {
        mockBackend(
            Response.json(
                {
                    registration: {
                        registrationId,
                        groupId,
                        status: 'pending_payment',
                        holdExpiresAt: '2030-01-01T12:01:00Z',
                    },
                },
                { headers: { Date: 'Tue, 01 Jan 2030 12:00:00 GMT' } },
            ),
        )
        const operation = operations[4]!
        const response = await operation.invoke(makeRequest(operation))
        expect(response.status).toBe(200)
        expect(response.headers.get('date')).toBe('Tue, 01 Jan 2030 12:00:00 GMT')
    })

    it('не пропускает бронь без обязательного срока через SDK и BFF', async () => {
        mockBackend(
            Response.json({
                registration: {
                    registrationId,
                    status: 'pending_payment',
                    holdExpiresAt: null,
                },
            }),
        )
        const operation = operations[4]!
        const response = await operation.invoke(makeRequest(operation))
        expect(response.status).toBe(502)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'cabinet_unavailable' },
        })
    })

    it.each(operations)(
        'возвращает $name через публичный SDK без credential и общего кэша',
        async (operation) => {
            const body = operation.upstream.includes('/event-registrations/')
                ? operation.body
                : { ...operation.body, token, credential: token }
            mockBackend(Response.json(body))

            const response = await operation.invoke(makeRequest(operation))

            expect(response.status).toBe(200)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(response.headers.has('authorization')).toBe(false)
            expect(response.headers.has('set-cookie')).toBe(false)
            await expect(response.json()).resolves.toStrictEqual(operation.body)
            expect(fetch).toHaveBeenCalledTimes(2)
            const { calls } = vi.mocked(fetch).mock
            expect(calls.map(([url]) => url)).toStrictEqual([
                sessionUrl,
                `http://backend.example.test/api/v1${operation.upstream}`,
            ])

            for (const [, init] of calls) {
                expect(init).toMatchObject({
                    cache: 'no-store',
                    credentials: 'omit',
                    redirect: 'error',
                })
            }

            expect([...new Headers(calls[0]?.[1]?.headers)]).toStrictEqual([
                ['authorization', `Bearer ${token}`],
                ['x-forwarded-for', '203.0.113.42'],
            ])
            expect([...new Headers(calls[1]?.[1]?.headers)]).toStrictEqual([
                ['authorization', `Bearer ${token}`],
                ...(operation.method === 'POST' ? [['idempotency-key', idempotencyKey]] : []),
                ['x-forwarded-for', '203.0.113.42'],
            ])
            expect(calls[1]?.[1]?.method).toBe(operation.method)
            expect(calls[1]?.[1]?.body).toBeUndefined()
        },
    )

    it.each([
        { registration: place, group },
        { registration: place, token, credential: token },
        { group: group.group, registration: place },
    ])('не пропускает смешанную или дополненную секретами оболочку единой заявки', async (body) => {
        mockBackend(Response.json(body))
        const operation = operations.find((item) => item.name === 'единая заявка, своё место')!
        const response = await operation.invoke(makeRequest(operation))
        expect(response.status).toBe(502)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'cabinet_unavailable' },
        })
    })

    it('поддерживает прямое серверное чтение с новым контекстом общей сессии', async () => {
        mockBackend(Response.json(list))
        const cabinet = await getParticipantCabinet()
        expect(cabinet.ownerUserId).toBe(ownerUserId)
        const result = await cabinet.listRegistrations('ru', { period: 'past', page: 2 })
        expect(result.data).toStrictEqual(list)
        expect(vi.mocked(fetch).mock.calls[1]?.[0]).toBe(
            `http://backend.example.test/api/v1/ru/me/registrations?page=2&period=past&page_size=${CABINET_PAGE_SIZE}`,
        )

        for (const [, init] of vi.mocked(fetch).mock.calls) {
            expect(new Headers(init?.headers).get('authorization')).toBe(
                'Bearer server-component-token',
            )
        }
    })

    it.each(operations)(
        'блокирует $name без cookie, игнорируя браузерный Bearer',
        async (operation) => {
            const incoming = makeRequest(operation)
            incoming.cookies.delete(participantSessionCookie)
            const response = await operation.invoke(incoming)
            expect(response.status).toBe(401)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(response.headers.has('set-cookie')).toBe(false)
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it.each(operations)(
        'требует корректный контекст владельца для операции $name',
        async (operation) => {
            for (const owner of [undefined, '', 'not-a-uuid', 'private@example.test']) {
                const incoming = makeRequest(operation)

                if (owner === undefined) {
                    incoming.headers.delete('X-Participant-Owner-Id')
                } else {
                    incoming.headers.set('X-Participant-Owner-Id', owner)
                }

                const response = await operation.invoke(incoming)
                expect(response.status).toBe(428)
                expect(response.headers.get('cache-control')).toBe('no-store')
                expect(fetch).not.toHaveBeenCalled()
            }
        },
    )

    it.each(operations)(
        'блокирует $name после смены cookie соседней вкладкой без отзыва новой сессии',
        async (operation) => {
            vi.mocked(fetch).mockResolvedValue(
                Response.json({ ...identity, user: { ...identity.user, id: otherOwnerUserId } }),
            )
            const incoming = makeRequest(operation)
            incoming.cookies.set(participantSessionCookie, 'other-owner-token')
            const response = await operation.invoke(incoming)
            expect(response.status).toBe(409)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(response.headers.has('set-cookie')).toBe(false)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'session_context_changed' },
            })
            expect(fetch).toHaveBeenCalledTimes(1)
            expect(vi.mocked(fetch).mock.calls[0]?.[0]).toBe(sessionUrl)
            expect(
                new Headers(vi.mocked(fetch).mock.calls[0]?.[1]?.headers).get('authorization'),
            ).toBe('Bearer other-owner-token')
        },
    )

    it('сохраняет захваченный токен между getSession и командой', async () => {
        const operation = operations[3]!
        const incoming = makeRequest(operation)
        const cookieRead = vi.spyOn(incoming.cookies, 'get')
        vi.mocked(fetch).mockImplementation(async (input, init) => {
            expect(new Headers(init?.headers).get('authorization')).toBe(`Bearer ${token}`)

            if (input === sessionUrl) {
                incoming.cookies.set(participantSessionCookie, 'other-owner-token')
                return Response.json(identity)
            }
            return Response.json(cancelled)
        })
        const response = await operation.invoke(incoming)
        expect(response.status).toBe(200)
        expect(fetch).toHaveBeenCalledTimes(2)
        expect(cookieRead).toHaveBeenCalledExactlyOnceWith(participantSessionCookie)
    })

    it.each([401, 503, 'invalid', 'network'])(
        'не вызывает бизнес-операцию при ошибке сессии %s',
        async (failure) => {
            if (failure === 'network') {
                vi.mocked(fetch).mockRejectedValue(new Error(token))
            } else {
                vi.mocked(fetch).mockResolvedValue(
                    failure === 'invalid'
                        ? Response.json({ user: { id: ownerUserId } })
                        : apiError('unauthorized', Number(failure)),
                )
            }

            const response = await operations[3]!.invoke(makeRequest(operations[3]))
            expect(response.status).toBe(failure === 401 ? 401 : 502)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: failure === 401 ? 'unauthorized' : 'identity_unavailable' },
            })
            expect(response.headers.has('set-cookie')).toBe(false)
            expect(fetch).toHaveBeenCalledTimes(1)
        },
    )

    it.each(['https://attacker.example.test', '', 'null', 'http://internal-next:3000'])(
        'отклоняет Origin %s до чтения сессии и отмены',
        async (origin) => {
            const operation = operations[3]!
            const incoming = makeRequest(operation)

            if (origin) {
                incoming.headers.set('Origin', origin)
            } else {
                incoming.headers.delete('Origin')
            }

            incoming.headers.set('X-Forwarded-Host', 'events.example.test')
            incoming.headers.set('X-Forwarded-Proto', 'https')
            const response = await operation.invoke(incoming)
            expect(response.status).toBe(403)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it('отклоняет непустое тело и отсутствующий, пустой или слишком длинный ключ отмены', async () => {
        const operation = operations[3]!

        for (const body of ['{}', 'null', ' ', '{"amountMinor":1}']) {
            const response = await operation.invoke(makeRequest(operation, body))
            expect(response.status).toBe(422)
        }

        for (const key of [undefined, '', ' ', 'a'.repeat(201)]) {
            const incoming = makeRequest(operation)

            if (key === undefined) {
                incoming.headers.delete('Idempotency-Key')
            } else {
                incoming.headers.set('Idempotency-Key', key)
            }

            const response = await operation.invoke(incoming)
            expect(response.status).toBe(422)
        }

        expect(fetch).not.toHaveBeenCalled()
    })

    it('передаёт только разрешённые параметры списка с фиксированным размером страницы', async () => {
        mockBackend(Response.json(list))
        const incoming = makeRequest({
            ...operations[0]!,
            path: '/registrations?locale=ru&period=past&page=2&page_size=999&url=https://attacker.test&token=secret',
        })
        const response = await readList(incoming)
        expect(response.status).toBe(200)
        expect(vi.mocked(fetch).mock.calls[1]?.[0]).toBe(
            `http://backend.example.test/api/v1/ru/me/registrations?page=2&period=past&page_size=${CABINET_PAGE_SIZE}`,
        )
    })

    it.each([
        'locale=de',
        '',
        'locale=en&locale=ru',
        'locale=en&period=all',
        'locale=en&page=1e2',
        'locale=en&page=2147483648',
        'locale=en&page=1&page=2',
    ])('отклоняет неверный запрос списка %s до API', async (query) => {
        const incoming = makeRequest({ ...operations[0]!, path: `/registrations?${query}` })
        const response = await readList(incoming)
        expect(response.status).toBe(422)
        expect(fetch).not.toHaveBeenCalled()
    })

    it.each(operations)(
        'возвращает 401 бизнес-операции $name без изменения cookie',
        async (operation) => {
            mockBackend(apiError('unauthorized', 401, { token }))
            const response = await operation.invoke(makeRequest(operation))
            expect(response.status).toBe(401)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(response.headers.has('set-cookie')).toBe(false)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'unauthorized' },
            })
        },
    )

    it.each(['identity', 'operation'])(
        'не удаляет новую сессию B запоздалым 401 запроса A от %s',
        async (source) => {
            let finishOldRequest: (response: Response) => void = () => undefined
            const oldRequestResult = new Promise<Response>((resolve) => {
                finishOldRequest = resolve
            })
            vi.mocked(fetch).mockImplementation(async (input, init) => {
                const authorization = new Headers(init?.headers).get('authorization')

                if (
                    authorization === `Bearer ${token}` &&
                    (source === 'identity' || input !== sessionUrl)
                ) {
                    return oldRequestResult
                }

                return input === sessionUrl
                    ? Response.json({
                          ...identity,
                          user: { ...identity.user, id: otherOwnerUserId },
                      })
                    : Response.json({ ...list, items: [] })
            })

            if (source === 'operation') {
                vi.mocked(fetch).mockResolvedValueOnce(Response.json(identity))
            }

            const oldResponse = readList(makeRequest())
            await vi.waitFor(() =>
                expect(fetch).toHaveBeenCalledTimes(source === 'identity' ? 1 : 2),
            )

            const newRequest = makeRequest()
            newRequest.cookies.set(participantSessionCookie, 'other-owner-token')
            newRequest.headers.set('X-Participant-Owner-Id', otherOwnerUserId)
            const currentResponse = await readList(newRequest)
            expect(currentResponse.status).toBe(200)
            await expect(currentResponse.json()).resolves.toStrictEqual({ ...list, items: [] })

            finishOldRequest(apiError('unauthorized', 401, { token }))
            const staleResponse = await oldResponse
            expect(staleResponse.status).toBe(401)
            expect(staleResponse.headers.get('cache-control')).toBe('no-store')
            expect(staleResponse.headers.has('set-cookie')).toBe(false)
            await expect(staleResponse.json()).resolves.toStrictEqual({
                error: { code: 'unauthorized' },
            })
        },
    )

    it.each([
        { code: 'registration_not_found', status: 404, details: {} },
        { code: 'registration_group_not_found', status: 404, details: {} },
        { code: 'registration_not_cancellable', status: 409, details: { reason: 'expired' } },
        { code: 'cancellation_closed', status: 409, details: {} },
        { code: 'idempotency_key_conflict', status: 409, details: {} },
        { code: 'invalid_cancellation_request', status: 422, details: {} },
        { code: 'rate_limited', status: 429, details: { retry_after: 3 } },
    ])('сохраняет безопасный код $code и разрешённые детали', async ({ code, details, status }) => {
        const upstream = apiError(code, status, {
            ...details,
            token,
            email: 'private@example.test',
        })

        if (status === 429) {
            upstream.headers.set('Retry-After', '3')
        }

        mockBackend(upstream)
        const response = await operations[3]!.invoke(makeRequest(operations[3]))
        expect(response.status).toBe(status)
        expect(response.headers.get('cache-control')).toBe('no-store')
        expect(response.headers.get('retry-after')).toBe(status === 429 ? '3' : null)
        await expect(response.json()).resolves.toStrictEqual({
            error: {
                code,
                requestId: 'EH-REQ-0123456789abcdef01234567',
                ...(Object.keys(details).length > 0 ? { details } : {}),
            },
        })
    })

    it('скрывает неизвестные коды, детали, небезопасный requestId и Retry-After', async () => {
        const upstream = apiError(token, 429, { token, retry_after: 3 }, token)
        upstream.headers.set('Retry-After', '3')
        mockBackend(upstream)
        const response = await readList(makeRequest())
        expect(response.status).toBe(502)
        expect(response.headers.has('retry-after')).toBe(false)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'cabinet_unavailable' },
        })
    })

    it.each([
        Response.json({ token }),
        new Response('invalid json'),
        Response.json({ error: { code: 'registration_not_found' } }, { status: 404 }),
        apiError(token, 503),
    ])('не выдаёт успех или персональные ошибки при невалидном ответе API', async (upstream) => {
        mockBackend(upstream)
        const response = await readList(makeRequest())
        expect(response.status).toBe(502)
        expect(response.headers.get('cache-control')).toBe('no-store')
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'cabinet_unavailable' },
        })
    })
})

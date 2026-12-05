import type { RegistrationHistoryPage } from '@repo/api'

import { NextRequest } from 'next/server'
import { describe, expect, it, vi } from 'vitest'

import { participantSessionCookie } from '#/server/participant-session'
import { GET as exportParticipants } from '@/api/participant/management-events/[eventId]/participants/export/route'
import { GET as readParticipants } from '@/api/participant/management-events/[eventId]/participants/route'
import { GET as readEvents } from '@/api/participant/management-events/route'
import { GET as readHistory } from '@/api/participant/management-registrations/[registrationId]/history/route'

vi.mock('server-only', () => ({}))
vi.mock('#/env/client', () => ({
    clientEnvironment: { NEXT_PUBLIC_FRONT_URL: 'https://events.example.test' },
}))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('next/headers', () => ({
    headers: async () => new Headers({ 'x-eventhub-client-ip': '203.0.113.42' }),
}))

const token = 'private-management-token'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const otherOwnerUserId = '019b1000-0000-7000-8000-000000000002'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const sessionUrl = 'http://backend.example.test/api/v1/auth/session'
const pagination = { page: 2, pageSize: 20, totalItems: 21 }
const history: RegistrationHistoryPage = {
    registration: {
        registrationId,
        groupId: '019b1000-0000-7000-8000-000000000004',
        eventId: '23',
        isGroupAuthor: false,
        participant: { name: 'Participant', email: 'participant@example.test' },
        event: {
            title: 'Event',
            url: '/event',
            startsAt: '2026-12-12T07:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
            published: true,
            lastReschedule: null,
        },
        status: 'confirmed',
        createdAt: '2026-11-18T11:32:00Z',
        holdExpiresAt: null,
        amountMinor: 0,
        currency: null,
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            pay: null,
            cancel: {
                allowed: false,
                reason: 'cancellation_closed',
                cutoffAt: '2026-12-12T06:45:00Z',
                financialConsequence: null,
            },
        },
    },
    pagination,
    timeline: [],
}

const reads = [
    ...(['organizer', 'admin'] as const).map((scope) => ({
        name: `events ${scope}`,
        query: `scope=${scope}&locale=en&page=2`,
        upstream: `/${scope}/events?locale=en&page=2&page_size=20`,
        role: scope === 'organizer' ? 'ROLE_ORGANIZER' : 'ROLE_ADMIN',
        data: { pagination, items: [] },
        invoke: readEvents,
    })),
    {
        name: 'admin history',
        query: 'locale=en&page=2',
        upstream: `/admin/registrations/${registrationId}/history?locale=en&page=2&page_size=20`,
        role: 'ROLE_ADMIN',
        data: history,
        invoke: async (request: NextRequest) =>
            readHistory(request, { params: Promise.resolve({ registrationId }) }),
    },
]

function makeRequest(query: string) {
    return new NextRequest(`http://internal-next:3000/api/participant/test?${query}`, {
        headers: {
            Cookie: `${participantSessionCookie}=${token}; unrelated=secret`,
            Authorization: 'Bearer forged-browser-credential',
            'X-Participant-Owner-Id': ownerUserId,
        },
    })
}

function session(role: string, id = ownerUserId) {
    return Response.json({
        user: { id, email: 'staff@example.test', roles: [role] },
        expiresAt: '2099-12-10T12:00:00Z',
    })
}

describe('Серверный адаптер управления', () => {
    it.each(reads)(
        '$name вызывает фиксированный SDK с серверным Bearer и no-store',
        async (read) => {
            vi.mocked(fetch).mockImplementation(async (url) =>
                url === sessionUrl
                    ? session(read.role)
                    : Response.json(
                          { ...read.data, token, credential: token },
                          { headers: { Authorization: `Bearer ${token}`, 'Set-Cookie': token } },
                      ),
            )

            const response = await read.invoke(makeRequest(read.query))

            expect(response.status).toBe(200)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(response.headers.has('authorization')).toBe(false)
            expect(response.headers.has('set-cookie')).toBe(false)
            await expect(response.json()).resolves.toStrictEqual(read.data)
            expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
                sessionUrl,
                `http://backend.example.test/api/v1${read.upstream}`,
            ])

            for (const [, init] of vi.mocked(fetch).mock.calls) {
                expect(init).toMatchObject({
                    method: 'GET',
                    cache: 'no-store',
                    credentials: 'omit',
                    redirect: 'error',
                })
                expect([...new Headers(init?.headers)]).toStrictEqual([
                    ['authorization', `Bearer ${token}`],
                    ['x-forwarded-for', '203.0.113.42'],
                ])
            }
        },
    )

    it.each(reads)(
        '$name сохраняет отказ API без перехода к другой области или /me',
        async (read) => {
            vi.mocked(fetch).mockImplementation(async (url) =>
                url === sessionUrl
                    ? session('ROLE_ORGANIZER')
                    : Response.json(
                          {
                              error: {
                                  code: 'forbidden',
                                  message: token,
                                  details: {},
                                  requestId: token,
                              },
                          },
                          { status: 403 },
                      ),
            )
            const response = await read.invoke(makeRequest(read.query))
            expect(response.status).toBe(403)
            expect(response.headers.get('cache-control')).toBe('no-store')
            await expect(response.json()).resolves.toStrictEqual({ error: { code: 'forbidden' } })
            expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
                sessionUrl,
                `http://backend.example.test/api/v1${read.upstream}`,
            ])
        },
    )

    const participants = async (request: NextRequest) =>
        readParticipants(request, { params: Promise.resolve({ eventId: '23' }) })
    const download = async (request: NextRequest) =>
        exportParticipants(request, { params: Promise.resolve({ eventId: '23' }) })

    it.each([
        { query: 'scope=../../admin&locale=en&page=1', invoke: readEvents },
        { query: 'scope=https://attacker.test&locale=en&page=1', invoke: readEvents },
        { query: 'scope=admin&scope=organizer&locale=en&page=1', invoke: readEvents },
        { query: 'scope=organizer&locale=en&page=1&path=/api/v1/admin/events', invoke: readEvents },
        {
            query: 'scope=organizer&locale=en&page=1&status=all&url=https://attacker.test',
            invoke: participants,
        },
        { query: 'scope=admin&status=all&baseUrl=https://attacker.test', invoke: download },
        { query: 'scope=/api/v1/admin/events&status=all', invoke: download },
        { query: 'locale=en&page=1&path=/api/v1/me/registrations', invoke: reads[2]!.invoke },
    ])('отклоняет произвольный путь или область: $query', async ({ invoke, query }) => {
        const response = await invoke(makeRequest(query))
        expect(response.status).toBe(422)
        expect(response.headers.get('cache-control')).toBe('no-store')
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'invalid_management_query' },
        })
        expect(fetch).not.toHaveBeenCalled()
    })

    it.each([
        { query: 'scope=organizer&status=confirmed', invoke: download },
        { query: 'scope=admin&status=confirmed', invoke: download },
        { query: 'locale=en&page=2', invoke: reads[2]!.invoke },
    ])('проверяет текущего владельца до операции $query', async ({ invoke, query }) => {
        vi.mocked(fetch).mockResolvedValue(session('ROLE_ADMIN', otherOwnerUserId))
        const response = await invoke(makeRequest(query))
        expect(response.status).toBe(409)
        expect(response.headers.get('cache-control')).toBe('no-store')
        expect(response.headers.has('set-cookie')).toBe(false)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'session_context_changed' },
        })
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([sessionUrl])
    })
})

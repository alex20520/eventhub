import { NextRequest } from 'next/server'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { participantSessionCookie } from '#/server/participant-session'
import { POST } from '@/api/participant/registrations/route'
import { GET } from '@/api/participant/session/route'

const environment = vi.hoisted(() => ({ NEXT_PUBLIC_FRONT_URL: 'https://events.example.test' }))
vi.mock('server-only', () => ({}))
vi.mock('#/env/client', () => ({ clientEnvironment: environment }))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('next/headers', () => ({
    headers: async () => new Headers({ 'x-eventhub-client-ip': '203.0.113.42' }),
}))

const token = 'registration-session-token'
const key = 'operation-1'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const body = {
    eventId: 'event-42',
    participants: [{ name: 'Colleague', email: 'colleague@example.test' }],
}

function request(
    requestBody: unknown = body,
    {
        authenticated = true,
        origin = environment.NEXT_PUBLIC_FRONT_URL,
    }: { authenticated?: boolean; origin?: string } = {},
) {
    return new NextRequest('http://internal-next:3000/api/participant/registrations', {
        method: 'POST',
        headers: {
            ...(origin ? { Origin: origin } : {}),
            ...(authenticated ? { Cookie: `${participantSessionCookie}=${token}` } : {}),
            'Content-Type': 'application/json',
            'Idempotency-Key': key,
            'X-Participant-Owner-Id': ownerUserId,
            Authorization: 'Bearer forged',
            Forwarded: 'for=192.0.2.1',
            'X-Forwarded-For': '192.0.2.1',
            Host: 'attacker.example.test',
        },
        body: JSON.stringify(requestBody),
    })
}

const identity = Response.json({
    user: {
        id: ownerUserId,
        email: 'participant@example.test',
        roles: ['ROLE_PARTICIPANT'],
    },
    expiresAt: '2099-12-10T12:34:56.789Z',
})

function mockBackend(registrationResponse: Response) {
    vi.mocked(fetch).mockImplementation(async (input) =>
        input === 'http://backend.example.test/api/v1/auth/session'
            ? identity.clone()
            : registrationResponse,
    )
}

function result(status: 200 | 201) {
    return Response.json(
        {
            groupId: 'group-42',
            eventId: 'event-42',
            amountMinor: status === 201 ? 0 : 1000,
            holdExpiresAt: status === 201 ? null : '2099-12-10T12:00:00Z',
            currency: status === 201 ? null : 'RUB',
            seats: [
                {
                    registrationId: 'seat-42',
                    participantName: 'Colleague',
                    status: status === 201 ? 'confirmed' : 'pending_payment',
                    amountMinor: status === 201 ? 0 : 1000,
                    currency: status === 201 ? null : 'RUB',
                },
            ],
        },
        { status },
    )
}

describe('participant registration server boundary', () => {
    beforeEach(() => {
        environment.NEXT_PUBLIC_FRONT_URL = 'https://events.example.test'
    })

    afterEach(() => {
        vi.restoreAllMocks()
    })

    it.each([201, 200] as const)(
        'forwards the generated registration body and key, preserving the upstream %s result',
        async (status) => {
            mockBackend(result(status))

            const response = await POST(request())

            expect(response.status).toBe(status)
            expect(response.headers.get('cache-control')).toBe('no-store')
            await expect(response.json()).resolves.toMatchObject({
                groupId: 'group-42',
                seats: [{ registrationId: 'seat-42' }],
            })

            const [url, init] = vi.mocked(fetch).mock.calls[1] ?? []
            expect(url).toBe('http://backend.example.test/api/v1/registrations')
            expect(init?.method).toBe('POST')
            expect(init?.body).toBe(JSON.stringify(body))
            expect([...new Headers(init?.headers)]).toStrictEqual([
                ['authorization', `Bearer ${token}`],
                ['content-type', 'application/json'],
                ['idempotency-key', key],
                ['x-forwarded-for', '203.0.113.42'],
            ])
        },
    )

    it('rejects a missing or malformed owner precondition before reading the session', async () => {
        for (const value of [
            undefined,
            '',
            'not-an-owner',
            'private@example.test',
            '-'.repeat(36),
            'a'.repeat(1000),
            `${ownerUserId},${ownerUserId}`,
        ]) {
            const incoming = request()

            if (value === undefined) {
                incoming.headers.delete('X-Participant-Owner-Id')
            } else {
                incoming.headers.set('X-Participant-Owner-Id', value)
            }

            const response = await POST(incoming)

            expect(response.status).toBe(428)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'participant_owner_precondition_required' },
            })
            expect(vi.mocked(fetch)).not.toHaveBeenCalled()
        }
    })

    it('rejects an owner mismatch without revoking the current cookie or creating', async () => {
        mockBackend(result(201))
        const incoming = request()
        incoming.headers.set('X-Participant-Owner-Id', '019b1000-0000-7000-8000-000000000002')

        const response = await POST(incoming)

        expect(response.status).toBe(409)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'participant_owner_mismatch' },
        })
        expect(response.headers.has('set-cookie')).toBe(false)
        expect(vi.mocked(fetch)).toHaveBeenCalledTimes(1)
        expect(vi.mocked(fetch).mock.calls[0]?.[0]).toBe(
            'http://backend.example.test/api/v1/auth/session',
        )
    })

    it('does not create under B when a delayed GET captured A before the POST', async () => {
        const otherOwner = '019b1000-0000-7000-8000-000000000002'
        let resolveRead: (response: Response) => void = () => undefined
        const capturedRead = new Promise<Response>((resolve) => {
            resolveRead = resolve
        })
        vi.mocked(fetch)
            .mockReturnValueOnce(capturedRead)
            .mockResolvedValueOnce(
                Response.json({
                    user: {
                        id: otherOwner,
                        email: 'other@example.test',
                        roles: ['ROLE_PARTICIPANT'],
                    },
                    expiresAt: '2099-12-10T12:34:56.789Z',
                }),
            )
        const getRequest = new NextRequest('https://events.example.test/api/participant/session', {
            headers: { Cookie: `${participantSessionCookie}=${token}` },
        })
        const delayedRead = GET(getRequest)
        await vi.waitFor(() => expect(vi.mocked(fetch)).toHaveBeenCalledTimes(1))
        const incoming = request()
        incoming.cookies.set(participantSessionCookie, 'other-owner-token')
        resolveRead(identity.clone())
        const readResponse = await delayedRead
        await expect(readResponse.json()).resolves.toMatchObject({
            user: { id: ownerUserId },
        })

        const response = await POST(incoming)

        expect(response.status).toBe(409)
        expect(response.headers.has('set-cookie')).toBe(false)
        expect(vi.mocked(fetch)).toHaveBeenCalledTimes(2)
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
            'http://backend.example.test/api/v1/auth/session',
            'http://backend.example.test/api/v1/auth/session',
        ])
        expect(new Headers(vi.mocked(fetch).mock.calls[1]?.[1]?.headers).get('authorization')).toBe(
            'Bearer other-owner-token',
        )
    })

    it.each([401, 503] as const)('fails closed for an unavailable session (%s)', async (status) => {
        vi.mocked(fetch).mockResolvedValue(
            status === 401
                ? Response.json({ error: { code: 'unauthorized' } }, { status })
                : new Response(null, { status }),
        )

        const response = await POST(request())

        expect(response.status).toBe(status === 401 ? 401 : 502)
        expect(response.headers.get('cache-control')).toBe('no-store')
        expect(response.headers.has('set-cookie')).toBe(false)
        expect(vi.mocked(fetch)).toHaveBeenCalledTimes(1)
        expect(vi.mocked(fetch).mock.calls[0]?.[0]).toBe(
            'http://backend.example.test/api/v1/auth/session',
        )
    })

    it('keeps the captured token for creation if the cookie store changes after identity lookup', async () => {
        const incoming = request()
        const cookieRead = vi.spyOn(incoming.cookies, 'get')
        vi.mocked(fetch).mockImplementation(async (input, init) => {
            expect(new Headers(init?.headers).get('authorization')).toBe(`Bearer ${token}`)

            if (input === 'http://backend.example.test/api/v1/auth/session') {
                incoming.cookies.set(participantSessionCookie, 'another-owner-token')
                return identity.clone()
            }

            return result(201)
        })

        const response = await POST(incoming)

        expect(response.status).toBe(201)
        expect(vi.mocked(fetch)).toHaveBeenCalledTimes(2)
        expect(cookieRead).toHaveBeenCalledExactlyOnceWith(participantSessionCookie)
    })

    it.each(['invalid-json', 'invalid-identity', 'network'] as const)(
        'does not create when session validation fails: %s',
        async (failure) => {
            if (failure === 'network') {
                vi.mocked(fetch).mockRejectedValue(new Error(`${token} private@example.test`))
            } else {
                vi.mocked(fetch).mockResolvedValue(
                    failure === 'invalid-json'
                        ? new Response('not json')
                        : Response.json({ user: { id: ownerUserId } }),
                )
            }

            const response = await POST(request())

            expect(response.status).toBe(502)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'identity_unavailable' },
            })
            expect(response.headers.has('set-cookie')).toBe(false)
            expect(vi.mocked(fetch)).toHaveBeenCalledTimes(1)
        },
    )

    it('preserves safe rate limit information from creation after identity validation', async () => {
        mockBackend(
            Response.json(
                {
                    error: {
                        code: 'rate_limited',
                        message: 'private@example.test',
                        details: { retry_after: 3 },
                        requestId: 'unsafe-private-id',
                    },
                },
                { status: 429, headers: { 'Retry-After': '3' } },
            ),
        )

        const response = await POST(request())

        expect(response.status).toBe(429)
        expect(response.headers.get('retry-after')).toBe('3')
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'rate_limited', details: { retry_after: 3 } },
        })
    })

    it.each(['https://attacker.example.test', '', 'null'])(
        'rejects %s Origin before any upstream call',
        async (origin) => {
            const response = await POST(request(body, { origin }))

            expect(response.status).toBe(403)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(vi.mocked(fetch)).not.toHaveBeenCalled()
        },
    )

    it('rejects a missing cookie without changing cookies or calling upstream', async () => {
        const response = await POST(request(body, { authenticated: false }))

        expect(response.status).toBe(401)
        expect(response.headers.get('cache-control')).toBe('no-store')
        expect(response.headers.has('set-cookie')).toBe(false)
        expect(vi.mocked(fetch)).not.toHaveBeenCalled()
    })

    it('rejects an invalid body or missing key before the generated client call', async () => {
        const invalidBody = await POST(
            request({
                ...body,
                browserUserId: 'must-not-be-forwarded',
            }),
        )
        expect(invalidBody.status).toBe(422)
        expect(vi.mocked(fetch)).not.toHaveBeenCalled()

        const missingKeyRequest = request()
        missingKeyRequest.headers.delete('Idempotency-Key')
        const missingKey = await POST(missingKeyRequest)
        expect(missingKey.status).toBe(422)
        expect(vi.mocked(fetch)).not.toHaveBeenCalled()
    })

    it('sanitizes upstream error details to the supported contract fields', async () => {
        mockBackend(
            Response.json(
                {
                    error: {
                        code: 'no_seats',
                        message: 'private@example.test',
                        details: {
                            available: 2,
                            token: 'secret',
                            emails: ['already@example.test'],
                        },
                        requestId: 'EH-REQ-0123456789abcdef01234567',
                    },
                },
                { status: 409 },
            ),
        )

        const response = await POST(request())

        expect(response.status).toBe(409)
        await expect(response.json()).resolves.toStrictEqual({
            error: {
                code: 'no_seats',
                details: { available: 2, emails: ['already@example.test'] },
                requestId: 'EH-REQ-0123456789abcdef01234567',
            },
        })
    })

    it('preserves only backend-shaped request IDs for known and unknown errors', async () => {
        mockBackend(
            Response.json(
                {
                    error: {
                        code: 'private-code',
                        message: 'private upstream message',
                        details: {},
                        requestId: 'EH-REQ-0123456789abcdef01234567',
                    },
                },
                { status: 409 },
            ),
        )

        const safeResponse = await POST(request())

        await expect(safeResponse.json()).resolves.toStrictEqual({
            error: {
                code: 'registration_unavailable',
                requestId: 'EH-REQ-0123456789abcdef01234567',
            },
        })

        mockBackend(
            Response.json(
                {
                    error: {
                        code: 'private-session-token',
                        message: 'private@example.test',
                        details: { emails: ['private@example.test'], token: 'secret' },
                        requestId: 'secret',
                    },
                },
                { status: 429, headers: { 'Retry-After': 'private-session-token' } },
            ),
        )

        const response = await POST(request())

        expect(response.status).toBe(429)
        expect(response.headers.has('retry-after')).toBe(false)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'registration_unavailable' },
        })
    })

    it('preserves cookies on upstream POST 401 and returns only the safe error', async () => {
        mockBackend(
            Response.json(
                {
                    error: {
                        code: 'unauthorized',
                        message: token,
                        details: { token },
                        requestId: token,
                    },
                },
                { status: 401 },
            ),
        )

        const response = await POST(request())

        expect(response.status).toBe(401)
        expect(response.headers.get('cache-control')).toBe('no-store')
        expect(response.headers.has('set-cookie')).toBe(false)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'unauthorized' },
        })
    })

    it('preserves quoted emails and bounded original values without browser row IDs', async () => {
        const originalBody = {
            eventId: ' event-42 ',
            participants: [{ name: ' Colleague ', email: ' "team@office"@example.test ' }],
        }
        mockBackend(result(201))

        const response = await POST(request(originalBody))

        expect(response.status).toBe(201)
        expect(vi.mocked(fetch).mock.calls[1]?.[1]?.body).toBe(JSON.stringify(originalBody))
    })
})

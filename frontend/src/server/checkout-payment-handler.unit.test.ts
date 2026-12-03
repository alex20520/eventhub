import { NextRequest } from 'next/server'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { participantSessionCookie } from '#/server/participant-session'
import { POST } from '@/api/participant/registration-groups/[groupId]/payments/route'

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

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const groupId = '019b1000-0000-7000-8000-000000000004'
const key = '019b1000-0000-4000-8000-000000000008'
const context = { params: Promise.resolve({ groupId }) }
const token = 'private-session-token'
const attempt = {
    groupId,
    paymentId: '019b1000-0000-7000-8000-000000000009',
    paymentVersion: 3,
    currentPaymentVersion: 3,
    attemptNumber: 1,
    status: 'pending',
    amountMinor: 20_000,
    currency: 'RUB',
    holdExpiresAt: '2099-12-10T12:15:00Z',
    redirectUrl: 'https://gateway.example.test/pay/server-attempt',
    createdAt: '2099-12-10T12:00:00Z',
}

const defaultBody = { paymentVersion: 3 }

function incoming(body: unknown = defaultBody) {
    return new NextRequest(
        `http://internal-next:3000/api/participant/registration-groups/${groupId}/payments`,
        {
            method: 'POST',
            headers: {
                Origin: 'https://events.example.test',
                Cookie: `${participantSessionCookie}=${token}`,
                'Content-Type': 'application/json',
                'Idempotency-Key': key,
                'X-Participant-Owner-Id': ownerUserId,
                Authorization: 'Bearer forged',
                Forwarded: 'for=192.0.2.1',
                'X-Forwarded-For': '192.0.2.1',
            },
            body: JSON.stringify(body),
        },
    )
}

async function postStatus(request: NextRequest) {
    const response = await POST(request, context)
    return response.status
}

function upstream(response: Response, actualOwner = ownerUserId) {
    vi.mocked(fetch).mockImplementation(async (input) =>
        input === 'http://backend.example.test/api/v1/auth/session'
            ? Response.json({
                  user: {
                      id: actualOwner,
                      email: 'owner@example.test',
                      roles: ['ROLE_PARTICIPANT'],
                  },
                  expiresAt: '2099-12-10T12:00:00Z',
              })
            : response,
    )
}

afterEach(() => vi.restoreAllMocks())

describe('checkout payment protected POST', () => {
    it.each([200, 201, 202])(
        'uses the generated SDK, captured Bearer and original key for %s',
        async (status) => {
            upstream(Response.json(attempt, { status }))
            const response = await POST(incoming(), context)
            expect(response.status).toBe(status)
            expect(response.headers.get('cache-control')).toBe('no-store')
            await expect(response.json()).resolves.toStrictEqual(attempt)
            expect(vi.mocked(fetch)).toHaveBeenCalledTimes(2)
            const [url, init] = vi.mocked(fetch).mock.calls[1]!
            expect(url).toBe(
                `http://backend.example.test/api/v1/registration-groups/${groupId}/payments`,
            )
            expect(init?.method).toBe('POST')
            expect(init?.body).toBe(JSON.stringify({ paymentVersion: 3 }))
            expect([...new Headers(init?.headers)]).toStrictEqual([
                ['authorization', `Bearer ${token}`],
                ['content-type', 'application/json'],
                ['idempotency-key', key],
                ['x-forwarded-for', '203.0.113.42'],
            ])
            expect(response.headers.has('set-cookie')).toBe(false)
        },
    )

    it.each([null, 'null', 'https://attacker.example.test'])(
        'rejects origin %s before the API',
        async (origin) => {
            const request = incoming()

            if (origin === null) {
                request.headers.delete('origin')
            } else {
                request.headers.set('origin', origin)
            }

            await expect(postStatus(request)).resolves.toBe(403)
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it('requires the owner precondition and a nonempty key before the API', async () => {
        const noOwner = incoming()
        noOwner.headers.delete('x-participant-owner-id')
        await expect(postStatus(noOwner)).resolves.toBe(428)
        const noKey = incoming()
        noKey.headers.delete('idempotency-key')
        await expect(postStatus(noKey)).resolves.toBe(422)
        expect(fetch).not.toHaveBeenCalled()
    })

    it.each([
        { paymentVersion: 0 },
        { paymentVersion: '3' },
        { paymentVersion: 3, amountMinor: 1 },
        null,
    ])('rejects an invalid or extended body: %j', async (body) => {
        await expect(postStatus(incoming(body))).resolves.toBe(422)
        expect(fetch).not.toHaveBeenCalled()
    })

    it('does not pay without a session or as a different owner', async () => {
        const noCookie = incoming()
        noCookie.cookies.delete(participantSessionCookie)
        await expect(postStatus(noCookie)).resolves.toBe(401)
        expect(fetch).not.toHaveBeenCalled()
        upstream(Response.json(attempt), '019b1000-0000-7000-8000-000000000002')
        const response = await POST(incoming(), context)
        expect(response.status).toBe(409)
        expect(fetch).toHaveBeenCalledTimes(1)
        expect(response.headers.has('set-cookie')).toBe(false)
    })

    it.each([404, 409, 422])(
        'preserves a contract refusal %s without private upstream data',
        async (status) => {
            upstream(
                Response.json(
                    {
                        error: {
                            code: 'payment_not_available',
                            message: token,
                            details: { reason: 'hold_expired', token },
                            requestId: token,
                        },
                    },
                    { status },
                ),
            )
            const response = await POST(incoming(), context)
            expect(response.status).toBe(status)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'payment_not_available' },
            })
            expect(response.headers.get('cache-control')).toBe('no-store')
        },
    )

    it.each(['network', 'malformed', 'server', 'unauthorized'])(
        'fails safely on %s without clearing a possibly replaced cookie',
        async (failure) => {
            upstream(
                failure === 'malformed'
                    ? Response.json({ token })
                    : new Response(null, { status: failure === 'unauthorized' ? 401 : 503 }),
            )

            if (failure === 'network') {
                vi.mocked(fetch).mockRejectedValue(new Error(token))
            }

            const response = await POST(incoming(), context)
            expect(response.status).toBe(failure === 'unauthorized' ? 401 : 502)
            expect(response.headers.has('set-cookie')).toBe(false)
            expect(JSON.stringify(await response.json())).not.toContain(token)
        },
    )
})

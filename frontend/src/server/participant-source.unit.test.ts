import { NextRequest } from 'next/server'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { chainProxy } from '#/proxy/chain'
import { injectHeaders } from '#/proxy/inject-headers'
import { participantIngress } from '#/proxy/participant-ingress'
import { participantClient, participantSessionCookie } from '#/server/participant-session'
import { POST } from '@/api/participant/registrations/route'

const context = vi.hoisted(() => ({ headers: new Headers() }))
vi.mock('server-only', () => ({}))
vi.mock('#/env/client', () => ({
    clientEnvironment: { NEXT_PUBLIC_FRONT_URL: 'https://events.example.test' },
}))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('next/headers', () => ({ headers: async () => context.headers }))

const secret = 'a'.repeat(64)
const owner = '019b1000-0000-7000-8000-000000000001'
const token = 'private-session-token'
const body = {
    eventId: 'source-test-event',
    participants: [{ name: 'Participant', email: 'participant@example.test' }],
}

afterEach(() => vi.unstubAllEnvs())

async function dispatch(address: string, spoofedAddress: string, suppliedSecret = secret) {
    vi.stubEnv('EVENTHUB_INGRESS_SECRET', secret)
    const request = new NextRequest('http://frontend/api/participant/registrations', {
        method: 'POST',
        headers: {
            Origin: 'https://events.example.test',
            Cookie: `${participantSessionCookie}=${token}`,
            'Content-Type': 'application/json',
            'Idempotency-Key': 'source-test-operation',
            'X-Participant-Owner-Id': owner,
            'X-EventHub-Client-IP': address,
            'X-EventHub-Ingress-Secret': suppliedSecret,
            Forwarded: `for=${spoofedAddress};host=attacker.test`,
            'X-Forwarded-For': `${spoofedAddress}, 192.0.2.1`,
            'X-Real-IP': spoofedAddress,
            Authorization: 'Bearer forged-browser-token',
        },
        body: JSON.stringify(body),
    })
    const response = await chainProxy([participantIngress, injectHeaders])(request)

    if (response.status !== 200) {
        return response
    }

    context.headers = new Headers()

    for (const [name, value] of response.headers) {
        if (name.startsWith('x-middleware-request-')) {
            context.headers.set(name.slice('x-middleware-request-'.length), value)
        }
    }

    expect(context.headers.has('x-eventhub-ingress-secret')).toBe(false)
    return POST(request)
}

function mockBackend() {
    vi.mocked(fetch).mockImplementation(async (url) =>
        url === 'http://backend.example.test/api/v1/auth/session'
            ? Response.json({
                  user: { id: owner, email: 'owner@example.test', roles: ['ROLE_PARTICIPANT'] },
                  expiresAt: '2099-12-10T12:00:00Z',
              })
            : Response.json(
                  { error: { code: 'rate_limited', details: { retry_after: 30 } } },
                  { status: 429, headers: { 'Retry-After': '30' } },
              ),
    )
}

describe('participant source through authenticated proxy and generated SDK', () => {
    it.each(['203.0.113.42', '2001:db8::42'])(
        'rebuilds the source %s independently of forged forwarding headers',
        async (address) => {
            mockBackend()
            const log = vi.spyOn(console, 'log')
            const error = vi.spyOn(console, 'error')

            for (const spoofed of ['192.0.2.100', '198.51.100.200']) {
                const response = await dispatch(address, spoofed)
                expect(response.status).toBe(429)
                expect(response.headers.get('retry-after')).toBe('30')
                await expect(response.text()).resolves.not.toContain(secret)
                expect(JSON.stringify([...response.headers])).not.toContain(secret)
            }

            expect(fetch).toHaveBeenCalledTimes(4)

            for (const [, init] of vi.mocked(fetch).mock.calls) {
                const headers = new Headers(init?.headers)
                expect(headers.get('x-forwarded-for')).toBe(address)
                expect(headers.get('authorization')).toBe(`Bearer ${token}`)

                for (const name of [
                    'forwarded',
                    'x-real-ip',
                    'x-eventhub-client-ip',
                    'x-eventhub-ingress-secret',
                    'cookie',
                ]) {
                    expect(headers.has(name)).toBe(false)
                }

                expect(JSON.stringify(init)).not.toContain(secret)
            }

            const registrations = vi
                .mocked(fetch)
                .mock.calls.filter(
                    ([url]) => url === 'http://backend.example.test/api/v1/registrations',
                )
            expect(registrations).toHaveLength(2)

            for (const [, init] of registrations) {
                expect(init?.body).toBe(JSON.stringify(body))
            }

            expect(log).not.toHaveBeenCalled()
            expect(error).not.toHaveBeenCalled()
        },
    )

    it('does not share the source between requests through the same adapter', async () => {
        mockBackend()

        for (const address of ['203.0.113.42', '198.51.100.42']) {
            await dispatch(address, '192.0.2.100')
        }

        expect(
            vi
                .mocked(fetch)
                .mock.calls.map(([, init]) => new Headers(init?.headers).get('x-forwarded-for')),
        ).toStrictEqual(['203.0.113.42', '203.0.113.42', '198.51.100.42', '198.51.100.42'])
    })

    it.each(['', 'forged', 'b'.repeat(64)])(
        'rejects unauthenticated ingress before Identity or registration',
        async (supplied) => {
            const response = await dispatch('203.0.113.42', '192.0.2.100', supplied)
            expect(response.status).toBe(403)
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it.each(['', 'unknown', '192.0.2.1, 198.51.100.1'])(
        'does not fall back to a shared source when verified address is invalid: %s',
        async (address) => {
            context.headers = new Headers({ 'x-eventhub-client-ip': address })
            await expect(participantClient(token)).rejects.toThrow(
                'Verified participant source is unavailable',
            )
            expect(fetch).not.toHaveBeenCalled()
        },
    )
})

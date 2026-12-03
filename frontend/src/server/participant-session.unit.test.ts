import type { MockInstance } from 'vitest'

import { NextRequest } from 'next/server'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import { getParticipantSession, participantSessionCookie } from '#/server/participant-session'
import { POST as requestCode } from '@/api/participant/email-codes/route'
import { GET as readSession, DELETE as revokeSession } from '@/api/participant/session/route'
import { POST as createSession } from '@/api/participant/sessions/route'

const environment = vi.hoisted(() => ({ NEXT_PUBLIC_FRONT_URL: 'https://events.example.test' }))
vi.mock('server-only', () => ({}))
vi.mock('#/env/client', () => ({ clientEnvironment: environment }))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('next/headers', () => ({
    cookies: async () => ({ get: () => ({ value: 'server-component-token' }) }),
    headers: async () => new Headers({ 'x-eventhub-client-ip': '203.0.113.42' }),
}))

const token = 'private-session-token'
const email = 'participant@example.test'
const code = '123456'
const expiresAt = '2099-12-10T12:34:56.789Z'
const identity = {
    user: {
        id: '019b1000-0000-7000-8000-000000000001',
        email,
        roles: ['ROLE_PARTICIPANT'],
    },
    expiresAt,
}

const mutations = [
    { name: 'request code', handler: requestCode, method: 'POST', body: { email } },
    { name: 'create session', handler: createSession, method: 'POST', body: { email, code } },
    { name: 'revoke session', handler: revokeSession, method: 'DELETE', body: undefined },
]

function request(
    method: string,
    body?: unknown,
    { authenticated = false, origin = environment.NEXT_PUBLIC_FRONT_URL } = {},
) {
    return new NextRequest('http://internal-next:3000/api/participant/session', {
        method,
        headers: {
            ...(origin ? { Origin: origin } : {}),
            ...(authenticated ? { Cookie: `${participantSessionCookie}=${token}` } : {}),
            'Content-Type': 'application/json',
            Authorization: 'Bearer browser-token-must-be-ignored',
            Host: 'untrusted.example.test',
            Forwarded: 'for=192.0.2.1;proto=https',
            'X-Forwarded-For': '192.0.2.1',
        },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    })
}

function apiError(status: number, errorCode = 'untrusted-upstream-code') {
    return Response.json(
        {
            error: {
                code: errorCode,
                message: `${token} ${email} ${code}`,
                details: { token, email, code },
                requestId: token,
            },
        },
        { status },
    )
}

function expectPrivate(response: Response) {
    expect(response.headers.get('cache-control')).toBe('no-store')
}

function expectCleared(response: Response) {
    expectPrivate(response)
    expect(response.headers.get('set-cookie')).toContain(`${participantSessionCookie}=;`)
    expect(response.headers.get('set-cookie')).toContain('Max-Age=0')
    expect(response.headers.get('set-cookie')).toContain('HttpOnly')
    expect(response.headers.get('set-cookie')).toContain('SameSite=lax')
    expect(response.headers.get('set-cookie')).toContain('Path=/')
}

describe('participant session server boundary', () => {
    const logSpies: MockInstance<typeof console.log>[] = []

    beforeEach(() => {
        environment.NEXT_PUBLIC_FRONT_URL = 'https://events.example.test'

        for (const method of ['log', 'info', 'warn', 'error', 'debug'] as const) {
            logSpies.push(vi.spyOn(console, method).mockReturnValue(undefined))
        }
    })

    function expectNoLogs() {
        for (const spy of logSpies.splice(0)) {
            expect(spy).not.toHaveBeenCalled()
            spy.mockRestore()
        }
    }

    afterEach(expectNoLogs)

    it('accepts 202 without claiming delivery or creating a session', async () => {
        vi.mocked(fetch).mockResolvedValue(new Response(null, { status: 202 }))
        const response = await requestCode(request('POST', { email, token }))
        expect(response.status).toBe(202)
        await expect(response.text()).resolves.toBe('')
        expect(response.headers.has('set-cookie')).toBe(false)
        expectPrivate(response)
        expect(fetch).toHaveBeenCalledExactlyOnceWith(
            'http://backend.example.test/api/v1/auth/email-codes',
            expect.objectContaining({
                method: 'POST',
                body: JSON.stringify({ email }),
                cache: 'no-store',
                credentials: 'omit',
                redirect: 'error',
            }),
        )
        const headers = new Headers(vi.mocked(fetch).mock.calls[0]?.[1]?.headers)
        expect([...headers.keys()]).toStrictEqual(['content-type', 'x-forwarded-for'])
    })

    it.each(['https:', 'http:'])('sets bounded HttpOnly Lax cookies over %s', async (protocol) => {
        environment.NEXT_PUBLIC_FRONT_URL = `${protocol}//events.example.test`
        vi.mocked(fetch).mockResolvedValue(Response.json({ token, expiresAt }, { status: 201 }))
        const response = await createSession(request('POST', { email, code }))
        expect(response.status).toBe(201)
        expectPrivate(response)
        await expect(response.json()).resolves.toStrictEqual({ authenticated: true, expiresAt })
        const cookie = response.cookies.get(participantSessionCookie)
        expect(cookie).toMatchObject({
            value: token,
            httpOnly: true,
            sameSite: 'lax',
            path: '/',
        })
        expect(Boolean(cookie?.secure)).toBe(protocol === 'https:')
        const cookieExpiry = cookie?.expires instanceof Date ? cookie.expires.getTime() : Number.NaN
        expect(cookieExpiry).toBe(Math.floor(Date.parse(expiresAt) / 1000) * 1000)
        expect(cookieExpiry).toBeLessThanOrEqual(Date.parse(expiresAt))
        expect(cookie?.maxAge).toBeUndefined()
        expect(cookie?.domain).toBeUndefined()
        expect(response.headers.has('authorization')).toBe(false)
        expect(fetch).toHaveBeenCalledWith(
            'http://backend.example.test/api/v1/auth/sessions',
            expect.objectContaining({ body: JSON.stringify({ email, code }), cache: 'no-store' }),
        )
    })

    it.each(['2000-01-01T00:00:00Z', 'invalid-date'])(
        'rejects unusable expiry %s',
        async (expiry) => {
            vi.mocked(fetch).mockResolvedValue(
                Response.json({ token, expiresAt: expiry }, { status: 201 }),
            )
            const response = await createSession(request('POST', { email, code }))
            expect(response.status).toBe(502)
            expect(response.headers.has('set-cookie')).toBe(false)
            expectPrivate(response)
            await expect(response.text()).resolves.not.toContain(token)
        },
    )

    it('reads only the validated current identity with server Bearer and no-store', async () => {
        vi.mocked(fetch).mockResolvedValue(Response.json({ ...identity, token, code }))
        const response = await readSession(request('GET', undefined, { authenticated: true }))
        expect(response.status).toBe(200)
        await expect(response.json()).resolves.toStrictEqual(identity)
        expectPrivate(response)
        expect(fetch).toHaveBeenCalledWith(
            'http://backend.example.test/api/v1/auth/session',
            expect.objectContaining({ method: 'GET', cache: 'no-store', credentials: 'omit' }),
        )
        const headers = new Headers(vi.mocked(fetch).mock.calls[0]?.[1]?.headers)
        expect([...headers]).toStrictEqual([
            ['authorization', `Bearer ${token}`],
            ['x-forwarded-for', '203.0.113.42'],
        ])
    })

    it('supports server component cookie reads through the same adapter', async () => {
        vi.mocked(fetch).mockResolvedValue(Response.json(identity))
        const result = await getParticipantSession()
        expect(result?.data).toStrictEqual(identity)
        expect(new Headers(vi.mocked(fetch).mock.calls[0]?.[1]?.headers).get('authorization')).toBe(
            'Bearer server-component-token',
        )
    })

    it('does not share identities or authorization headers between sessions', async () => {
        const otherIdentity = {
            ...identity,
            user: { ...identity.user, email: 'other@example.test' },
        }
        vi.mocked(fetch)
            .mockResolvedValueOnce(Response.json(identity))
            .mockResolvedValueOnce(Response.json(otherIdentity))
        const first = await readSession(request('GET', undefined, { authenticated: true }))
        const otherRequest = request('GET', undefined, { authenticated: true })
        otherRequest.cookies.set(participantSessionCookie, 'other-token')
        const second = await readSession(otherRequest)
        await expect(first.json()).resolves.toStrictEqual(identity)
        await expect(second.json()).resolves.toStrictEqual(otherIdentity)
        const { calls } = vi.mocked(fetch).mock
        expect(new Headers(calls[0]?.[1]?.headers).get('authorization')).toBe(`Bearer ${token}`)
        expect(new Headers(calls[1]?.[1]?.headers).get('authorization')).toBe('Bearer other-token')
    })

    it('rejects missing cookies without accepting browser Authorization', async () => {
        const response = await readSession(request('GET'))
        expect(response.status).toBe(401)
        expectPrivate(response)
        expect(response.headers.has('set-cookie')).toBe(false)
        expect(fetch).not.toHaveBeenCalled()
    })

    it('rejects an invalid session on 401 without changing the cookie or exposing the upstream error', async () => {
        vi.mocked(fetch).mockResolvedValue(apiError(401))
        const response = await readSession(request('GET', undefined, { authenticated: true }))
        expect(response.status).toBe(401)
        expectPrivate(response)
        expect(response.headers.has('set-cookie')).toBe(false)
        await expect(response.json()).resolves.toStrictEqual({ error: { code: 'unauthorized' } })
    })

    it.each([204, 401])('clears the session after revoke returns %s', async (status) => {
        vi.mocked(fetch).mockResolvedValue(
            status === 204 ? new Response(null, { status }) : apiError(status),
        )
        const response = await revokeSession(request('DELETE', undefined, { authenticated: true }))
        expect(response.status).toBe(204)
        await expect(response.text()).resolves.toBe('')
        expectCleared(response)
        expect(fetch).toHaveBeenCalledWith(
            'http://backend.example.test/api/v1/auth/session',
            expect.objectContaining({ method: 'DELETE', cache: 'no-store' }),
        )
        expect(new Headers(vi.mocked(fetch).mock.calls[0]?.[1]?.headers).get('authorization')).toBe(
            `Bearer ${token}`,
        )
    })

    it('allows local logout without a cookie and without an API call', async () => {
        const response = await revokeSession(request('DELETE'))
        expect(response.status).toBe(204)
        expectCleared(response)
        expect(fetch).not.toHaveBeenCalled()
    })

    it.each(['network', '500', 'unexpected-200'])(
        'does not confirm failed revoke: %s',
        async (failure) => {
            if (failure === 'network') {
                vi.mocked(fetch).mockRejectedValue(new Error(`${token} ${email} ${code}`))
            } else {
                vi.mocked(fetch).mockResolvedValue(apiError(failure === '500' ? 500 : 200))
            }

            const response = await revokeSession(
                request('DELETE', undefined, { authenticated: true }),
            )
            expect(response.status).toBe(502)
            expectCleared(response)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'session_revoke_unconfirmed' },
            })
        },
    )

    it.each(mutations)(
        '$name rejects foreign, missing and null Origin before any API operation',
        async ({ body, handler, method }) => {
            for (const origin of ['https://attacker.example.test', '', 'null']) {
                const response = await handler(
                    request(method, body, { origin, authenticated: true }),
                )
                expect(response.status).toBe(403)
                expectPrivate(response)
                await expect(response.json()).resolves.toStrictEqual({
                    error: { code: 'invalid_origin' },
                })
                expect(response.headers.has('set-cookie')).toBe(false)
                expect(fetch).not.toHaveBeenCalled()
            }
        },
    )

    it.each(mutations)(
        '$name rejects direct internal-origin requests despite forged public routing headers',
        async ({ body, handler, method }) => {
            const directRequest = request(method, body, {
                origin: 'http://internal-next:3000',
                authenticated: true,
            })
            directRequest.headers.set('Host', 'internal-next:3000')
            directRequest.headers.set('X-Forwarded-Host', 'events.example.test')
            directRequest.headers.set('X-Forwarded-Proto', 'https')
            directRequest.headers.set(
                'Forwarded',
                'for=192.0.2.1;host=events.example.test;proto=https',
            )
            const response = await handler(directRequest)
            expect(response.status).toBe(403)
            expectPrivate(response)
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it.each([
        {
            name: 'request code',
            handler: requestCode,
            method: 'POST',
            body: { email },
            response: () => new Response(null, { status: 202 }),
            status: 202,
            headers: [['content-type', 'application/json']],
        },
        {
            name: 'create session',
            handler: createSession,
            method: 'POST',
            body: { email, code },
            response: () => Response.json({ token, expiresAt }, { status: 201 }),
            status: 201,
            headers: [['content-type', 'application/json']],
        },
        {
            name: 'read session',
            handler: readSession,
            method: 'GET',
            body: undefined,
            response: () => Response.json(identity),
            status: 200,
            headers: [['authorization', `Bearer ${token}`]],
        },
        {
            name: 'revoke session',
            handler: revokeSession,
            method: 'DELETE',
            body: undefined,
            response: () => new Response(null, { status: 204 }),
            status: 204,
            headers: [['authorization', `Bearer ${token}`]],
        },
    ])(
        '$name sends identical backend requests despite spoofed client headers',
        async (operation) => {
            vi.mocked(fetch).mockImplementation(async () => operation.response())
            const sourceHeaders = [
                'authorization',
                'host',
                'forwarded',
                'x-forwarded-for',
                'x-forwarded-host',
                'x-forwarded-proto',
                'x-real-ip',
                'x-client-ip',
                'true-client-ip',
                'cf-connecting-ip',
                'via',
                'x-url',
            ]

            for (const source of [undefined, '192.0.2.1', '198.51.100.2']) {
                const incoming = request(operation.method, operation.body, { authenticated: true })

                for (const header of sourceHeaders) {
                    incoming.headers.delete(header)
                }

                if (source !== undefined) {
                    for (const header of sourceHeaders) {
                        incoming.headers.set(header, source)
                    }

                    incoming.headers.set('Forwarded', `for=${source};host=attacker.test;proto=http`)
                    incoming.headers.set('X-Forwarded-For', `${source}, 203.0.113.3`)
                    incoming.headers.set('Authorization', `Bearer forged-${source}`)
                    incoming.headers.set('Host', 'attacker.test')
                    incoming.headers.set(
                        'Cookie',
                        `${participantSessionCookie}=${token}; other=secret`,
                    )
                }

                const result = await operation.handler(incoming)
                expect(result.status).toBe(operation.status)
            }

            expect(fetch).toHaveBeenCalledTimes(3)
            const requests = vi.mocked(fetch).mock.calls.map(([url, init]) => ({
                url,
                ...init,
                headers: [...new Headers(init?.headers)],
            }))
            expect(requests[0]?.headers).toStrictEqual([
                ...operation.headers,
                ['x-forwarded-for', '203.0.113.42'],
            ])
            expect(requests[1]).toStrictEqual(requests[0])
            expect(requests[2]).toStrictEqual(requests[0])
            expect(requests[0]?.url).toMatch(/^http:\/\/backend\.example\.test\/api\/v1\/auth\//)
        },
    )

    it('retains rate-limit status and safe Retry-After without upstream bodies', async () => {
        const upstream = apiError(429)
        upstream.headers.set('Retry-After', '30')
        vi.mocked(fetch).mockResolvedValue(upstream)
        const response = await requestCode(request('POST', { email }))
        expect(response.status).toBe(429)
        expect(response.headers.get('retry-after')).toBe('30')
        expectPrivate(response)
        await expect(response.json()).resolves.toStrictEqual({ error: { code: 'rate_limited' } })
    })

    it.each([
        [401, 'invalid_code'],
        [422, 'invalid_input'],
    ] as const)('returns only the public session error for %i', async (status, errorCode) => {
        vi.mocked(fetch).mockResolvedValue(apiError(status, errorCode))
        const response = await createSession(request('POST', { email, code }))
        expect(response.status).toBe(status)
        expectPrivate(response)
        expect(response.headers.has('set-cookie')).toBe(false)
        await expect(response.json()).resolves.toStrictEqual({ error: { code: errorCode } })
    })

    it('rejects an unrecognized upstream session error', async () => {
        vi.mocked(fetch).mockResolvedValue(apiError(401))
        const response = await createSession(request('POST', { email, code }))
        expect(response.status).toBe(502)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'identity_unavailable' },
        })
    })

    it('rejects invalid local input without logging or sending personal payloads', async () => {
        const response = await createSession(request('POST', { email, code: 'bad' }))
        expect(response.status).toBe(422)
        expectPrivate(response)
        await expect(response.json()).resolves.toStrictEqual({
            error: { code: 'invalid_input' },
        })
        expect(fetch).not.toHaveBeenCalled()
    })

    it.each([requestCode, createSession, readSession])(
        'returns a sanitized non-cacheable failure on network errors',
        async (handler) => {
            vi.mocked(fetch).mockRejectedValue(new Error(`${token} ${email} ${code}`))
            const response = await handler(
                request('POST', { email, code }, { authenticated: true }),
            )
            expect(response.status).toBe(502)
            expectPrivate(response)
            await expect(response.json()).resolves.toStrictEqual({
                error: { code: 'identity_unavailable' },
            })
        },
    )
})

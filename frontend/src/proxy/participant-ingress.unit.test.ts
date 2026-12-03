import { NextRequest, NextResponse } from 'next/server'
import { afterEach, describe, expect, it, vi } from 'vitest'

import { chainProxy } from '#/proxy/chain'
import { participantIngress } from '#/proxy/participant-ingress'

const secret = 'a'.repeat(64)

afterEach(() => vi.unstubAllEnvs())

describe('participant ingress', () => {
    it.each(['', 'client-forgery', 'b'.repeat(64)])(
        'rejects missing and forged secrets before the next stage',
        async (supplied) => {
            vi.stubEnv('EVENTHUB_INGRESS_SECRET', secret)
            const later = vi.fn(() => NextResponse.next())
            const response = await chainProxy([participantIngress, later])(
                new NextRequest('http://frontend/api/participant/session', {
                    headers: {
                        'x-eventhub-ingress-secret': supplied,
                        'x-eventhub-client-ip': '127.0.0.1',
                    },
                }),
            )
            expect(response.status).toBe(403)
            expect(response.headers.get('cache-control')).toBe('no-store')
            expect(later).not.toHaveBeenCalled()
        },
    )

    it.each([undefined, '', 'short', 'z'.repeat(64)])(
        'fails closed for missing or invalid configuration',
        async (value) => {
            vi.stubEnv('EVENTHUB_INGRESS_SECRET', value)
            const response = await chainProxy([participantIngress])(
                new NextRequest('http://frontend/ru/auth'),
            )
            expect(response.status).toBe(503)
            expect(response.headers.get('cache-control')).toBe('no-store')
        },
    )

    it.each(['', '192.0.2.1, 198.51.100.1', 'unknown', '192.0.2.256'])(
        'rejects invalid client addresses before the next stage',
        async (address) => {
            vi.stubEnv('EVENTHUB_INGRESS_SECRET', secret)
            const later = vi.fn(() => NextResponse.next())
            const response = await chainProxy([participantIngress, later])(
                new NextRequest('http://frontend/api/participant/session', {
                    headers: {
                        'x-eventhub-ingress-secret': secret,
                        'x-eventhub-client-ip': address,
                    },
                }),
            )
            expect(response.status).toBe(403)
            expect(later).not.toHaveBeenCalled()
        },
    )

    it.each(['192.0.2.1', '2001:db8::1'])(
        'accepts authenticated IPv4 and IPv6 without exposing ingress headers',
        async (address) => {
            vi.stubEnv('EVENTHUB_INGRESS_SECRET', secret)
            const response = await chainProxy([participantIngress])(
                new NextRequest('http://frontend/api/participant/session', {
                    headers: {
                        'x-eventhub-ingress-secret': secret,
                        'x-eventhub-client-ip': address,
                    },
                }),
            )
            expect(response.status).toBe(200)
            expect(response.headers.has('x-eventhub-ingress-secret')).toBe(false)
            expect(response.headers.has('x-eventhub-client-ip')).toBe(false)
        },
    )
})

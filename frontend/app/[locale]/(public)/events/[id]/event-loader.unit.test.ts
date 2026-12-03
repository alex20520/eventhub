import { beforeEach, describe, expect, it, vi } from 'vitest'

import { eventFixture } from '#/tests/fixtures/catalog/event'
import { loadEvent } from '@/[locale]/(public)/events/[id]/event-loader'

const cookie = vi.hoisted(() => ({ token: undefined as string | undefined }))

vi.mock('server-only', () => ({}))
vi.mock('next/headers', () => ({
    headers: async () => new Headers({ 'x-eventhub-client-ip': '203.0.113.42' }),
    cookies: async () => ({
        get: (name: string) =>
            name === 'eventhub-participant-session' && cookie.token !== undefined
                ? { value: cookie.token }
                : undefined,
    }),
}))
vi.mock('#/env/server', () => ({
    serverEnvironment: { BACK_INTERNAL_URL: 'http://backend.example.test' },
}))
vi.mock('#/observability/logger', () => ({ default: { error: vi.fn() } }))

beforeEach(() => {
    cookie.token = undefined
})

describe('Общая сессия при чтении мероприятия', () => {
    it.each([undefined, 'private-participant-token'])(
        'передаёт только серверный credential при сессии %s',
        async (token) => {
            cookie.token = token
            const event = eventFixture()
            const fetchMock = vi
                .fn<typeof fetch>()
                .mockResolvedValue(Response.json({ schemaVersion: 1, event }))
            vi.stubGlobal('fetch', fetchMock)
            await expect(loadEvent('one', 'en')).resolves.toStrictEqual(event)
            expect(fetchMock).toHaveBeenCalledTimes(1)
            const [url, init] = fetchMock.mock.calls[0] ?? []
            expect(url).toBe('http://backend.example.test/api/v1/en/events/one')
            expect(init).toMatchObject({
                cache: 'no-store',
                credentials: 'omit',
                redirect: 'error',
            })
            const headers = new Headers(init?.headers)
            expect(headers.get('Authorization')).toBe(
                token === undefined ? null : `Bearer ${token}`,
            )
            expect(headers.get('Cookie')).toBeNull()
        },
    )

    it('после 401 повторяет публичный GET без токена', async () => {
        cookie.token = 'expired'
        const event = eventFixture()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(
                Response.json({ error: { code: 'unauthorized' } }, { status: 401 }),
            )
            .mockResolvedValueOnce(Response.json({ schemaVersion: 1, event }))
        vi.stubGlobal('fetch', fetchMock)
        await expect(loadEvent('one', 'ru')).resolves.toStrictEqual(event)
        expect(
            fetchMock.mock.calls.map(([, init]) => new Headers(init?.headers).get('Authorization')),
        ).toStrictEqual(['Bearer expired', null])
    })

    it('отклоняет ответ 200 с мероприятием и лишним полем error', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                Response.json({
                    schemaVersion: 1,
                    event: eventFixture(),
                    error: 'event_not_found',
                }),
            ),
        )
        await expect(loadEvent('one', 'ru')).resolves.toHaveProperty('requestId')
    })

    it('передаёт сменившуюся cookie новым чтением без общего кэша', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValue(Response.json({ schemaVersion: 1, status: 'unpublished' }))
        vi.stubGlobal('fetch', fetchMock)
        cookie.token = 'first-owner'
        await loadEvent('one', 'ru')
        cookie.token = 'second-owner'
        await loadEvent('one', 'ru')
        expect(
            fetchMock.mock.calls.map(([, init]) => new Headers(init?.headers).get('Authorization')),
        ).toStrictEqual(['Bearer first-owner', 'Bearer second-owner'])
    })

    it('принимает нейтральный ответ API для представителя без собственного места', async () => {
        cookie.token = 'representative-without-seat'
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(Response.json({ schemaVersion: 1, status: 'unpublished' })),
        )
        await expect(loadEvent('one', 'ru')).resolves.toStrictEqual({ status: 'unpublished' })
    })

    it('не показывает вложенные снятые детали без серверной сессии', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                Response.json({
                    schemaVersion: 1,
                    status: 'unpublished',
                    event: eventFixture({ title: 'PRIVATE SECRET' }),
                }),
            ),
        )
        await expect(loadEvent('one', 'ru')).resolves.toStrictEqual({ status: 'unpublished' })
    })

    it('передаёт разрешённые API полные сведения вместе с маркером снятия', async () => {
        cookie.token = 'active-seat-owner'
        const event = eventFixture({
            availability: {
                availableSeats: 0,
                canRegister: false,
                reason: 'registration_closed',
                calculatedAt: '2026-12-02T12:00:00Z',
            },
        })
        vi.stubGlobal(
            'fetch',
            vi
                .fn()
                .mockResolvedValue(
                    Response.json({ schemaVersion: 1, status: 'unpublished', event }),
                ),
        )
        await expect(loadEvent('one', 'en')).resolves.toStrictEqual({
            status: 'unpublished',
            event,
        })
    })

    it('сохраняет серверный отказ 404 без попытки обойти его данными места', async () => {
        cookie.token = 'cancelled-seat-owner'
        const fetchMock = vi
            .fn()
            .mockResolvedValue(Response.json({ error: 'event_not_found' }, { status: 404 }))
        vi.stubGlobal('fetch', fetchMock)
        await expect(loadEvent('one', 'en')).resolves.toBeNull()
        expect(fetchMock).toHaveBeenCalledTimes(1)
    })
})

import type { CancelRegistrationResponse, MyRegistrationItem } from '@repo/api'

import type { ParticipantSessionAccess } from '#/modules/participant-session/session-context'

import { zCancelRegistrationResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { describe, expect, it, vi } from 'vitest'

import {
    cancellationOperationContextKey,
    participantOperationContextKey,
} from '#/modules/participant-session/operation-context'
import { createCabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-recovery'

vi.mock(
    '@/[locale]/(private)/cabinet/event-registrations/[groupId]/actions',
    async () => import('#/tests/mocks/cancel-registration-action'),
)

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const otherId = '019b1000-0000-7000-8000-000000000005'
const groupId = '019b1000-0000-7000-8000-000000000004'
const key = '019b1000-0000-7000-8000-000000000006'
const requestId = 'EH-REQ-123456789012345678901234'

function result(): CancelRegistrationResponse {
    return zCancelRegistrationResponse.parse({
        cancellation: {
            cancellationId: '019b1000-0000-7000-8000-000000000010',
            registrationId,
            groupId,
            status: 'cancelled',
            cancelledAt: '2026-12-01T10:00:00Z',
            actorId: ownerUserId,
            startsAtAtCancellation: '2026-12-02T10:00:00Z',
            refundWindow: 'at_or_before_24h',
        },
        financial: { status: 'not_required', reason: 'free_seat', payments: [], refunds: [] },
        refunds: [],
    })
}

function seat(cancelled = false): MyRegistrationItem {
    const accepted = result()
    return zMyRegistrationResponse.parse({
        registration: {
            registrationId,
            groupId,
            eventId: 'event',
            isGroupAuthor: false,
            participant: { name: 'Participant', email: 'participant@example.test' },
            event: {
                title: 'Event',
                url: '/api/v1/ru/events/event',
                startsAt: '2099-12-10T12:00:00Z',
                endsAt: null,
                timezone: 'UTC',
                published: true,
                lastReschedule: null,
            },
            status: cancelled ? 'cancelled' : 'confirmed',
            createdAt: '2026-12-01T10:00:00Z',
            holdExpiresAt: null,
            amountMinor: 0,
            currency: null,
            cancellation: cancelled ? accepted.cancellation : null,
            financial: cancelled ? accepted.financial : null,
            payment: null,
            refund: null,
            actions: {
                cancel: {
                    allowed: !cancelled,
                    reason: cancelled ? 'cancelled' : null,
                    cutoffAt: '2099-12-10T11:45:00Z',
                    financialConsequence: cancelled
                        ? null
                        : {
                              status: 'not_required',
                              reason: 'free_seat',
                              amountMinor: 0,
                              currency: null,
                          },
                },
                pay: null,
            },
        },
    }).registration
}

function setup() {
    const values = new Map<string, string>()
    const storage = {
        getItem: vi.fn((name: string) => values.get(name) ?? null),
        setItem: vi.fn((name: string, value: string) => {
            values.set(name, value)
        }),
        removeItem: vi.fn((name: string) => {
            values.delete(name)
        }),
    }
    const fetchMock = vi
        .fn<typeof fetch>()
        .mockImplementation(async () => Response.json({ registration: seat() }))
    vi.stubGlobal('fetch', fetchMock)
    const newKey = vi.fn(() => key)
    let time = Date.parse('2026-12-03T10:00:00Z')
    const session = {
        runAction: (async (_owner, operation) =>
            operation()) as ParticipantSessionAccess['runAction'],
        ownerUserId,
        runProtected: vi.fn(async (_owner: string, action: () => Promise<Response>) => action()),
    }

    function create(id = registrationId) {
        return createCabinetCancellation({
            registrationId: id,
            locale: 'ru',
            session,
            storage: () => storage,
            newKey,
            now: () => time,
        })
    }

    function save(id = registrationId, changes: Record<string, unknown> = {}) {
        values.set(
            cancellationOperationContextKey,
            JSON.stringify({
                ownerUserId,
                cancellations: [
                    { registrationId: id, key, pending: true, retryAt: null, ...changes },
                ],
            }),
        )
    }
    return {
        values,
        storage,
        fetchMock,
        session,
        newKey,
        create,
        save,
        advance: (ms: number) => {
            time += ms
        },
    }
}

describe('Восстановление отмены конкретного места', () => {
    it('сохраняет контекст регистрации при открытии и отмене места', async () => {
        const test = setup()
        const registration = JSON.stringify({ ownerUserId, eventId: 'other-event' })
        test.values.set(participantOperationContextKey, registration)
        const operation = test.create()
        await operation.initialize()
        test.fetchMock.mockResolvedValueOnce(Response.json(result()))
        await operation.handleConfirm()
        expect(test.values.get(participantOperationContextKey)).toBe(registration)
    })

    it('сохраняет минимальный контекст до POST и блокирует двойное подтверждение и повтор', async () => {
        const test = setup()
        const response = Promise.withResolvers<Response>()
        test.fetchMock.mockImplementationOnce(async (_url, options) => {
            expect(options?.method).toBe('POST')
            expect(JSON.parse(test.values.get(cancellationOperationContextKey)!)).toStrictEqual({
                ownerUserId,
                cancellations: [{ registrationId, key, pending: true, retryAt: null }],
            })
            return response.promise
        })
        const operation = test.create()
        await operation.initialize()
        expect(test.newKey).not.toHaveBeenCalled()
        const sending = operation.handleConfirm()
        await Promise.all([operation.handleConfirm(), operation.retry(), operation.refresh()])
        await vi.waitFor(() => expect(test.fetchMock).toHaveBeenCalledTimes(1))
        expect(operation.getSnapshot().state.status).toBe('submitting')
        response.resolve(Response.json(result()))
        await sending
        expect(test.newKey).toHaveBeenCalledTimes(1)
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
    })

    it.each(['network', '500', 'invalid', 'wrong-seat', 'invalid-error'])(
        'сохраняет неизвестный исход %s и повторяет только явно с исходной парой ID и ключом',
        async (failure) => {
            const test = setup()
            const wrong = result()
            wrong.cancellation.registrationId = otherId

            if (failure === 'network') {
                test.fetchMock.mockRejectedValueOnce(new Error('offline'))
            } else {
                const responses: Record<string, Response> = {
                    '500': new Response(null, { status: 500 }),
                    invalid: Response.json({}),
                    'invalid-error': Response.json({}, { status: 409 }),
                    'wrong-seat': Response.json(wrong),
                }
                test.fetchMock.mockResolvedValueOnce(responses[failure]!)
            }

            const operation = test.create()
            await operation.initialize()
            await operation.handleConfirm()
            expect(operation.getSnapshot().state.status).toBe('unknown')
            expect(test.values.has(cancellationOperationContextKey)).toBe(true)
            await operation.refresh()
            expect(test.fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual([
                'POST',
                'GET',
                'GET',
            ])
            test.fetchMock.mockResolvedValueOnce(Response.json(result()))
            await operation.retry()
            const posts = test.fetchMock.mock.calls.filter(
                ([, options]) => options?.method === 'POST',
            )
            expect(posts).toHaveLength(2)

            for (const [url, options] of posts) {
                expect(url).toBe(`/api/participant/registrations/${registrationId}/cancellation`)
                expect(options?.headers).toStrictEqual({
                    'Idempotency-Key': key,
                    'x-participant-owner-id': ownerUserId,
                })
                expect(options?.body).toBeUndefined()
                expect(options?.cache).toBe('no-store')
            }

            expect(test.newKey).toHaveBeenCalledTimes(1)
            expect(test.values.has(cancellationOperationContextKey)).toBe(false)
        },
    )

    it('после reload сначала читает место и не меняет исходный ключ при явном повторе', async () => {
        const test = setup()
        test.fetchMock.mockRejectedValueOnce(new Error('response lost'))
        const first = test.create()
        await first.initialize()
        await first.handleConfirm()
        test.fetchMock.mockClear()
        const reloaded = test.create()
        await reloaded.initialize()
        await reloaded.initialize()
        expect(test.fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual([
            'GET',
        ])
        expect(reloaded.getSnapshot().state.status).toBe('unknown')
        test.fetchMock.mockResolvedValueOnce(Response.json(result()))
        await reloaded.retry()
        expect(test.fetchMock.mock.calls[1]?.[1]?.headers).toStrictEqual({
            'Idempotency-Key': key,
            'x-participant-owner-id': ownerUserId,
        })
        expect(test.newKey).toHaveBeenCalledTimes(1)
    })

    it('завершает восстановление по GET отменённого места с сохранённым решением и деньгами без POST', async () => {
        const test = setup()
        test.save()
        test.fetchMock.mockResolvedValueOnce(Response.json({ registration: seat(true) }))
        const operation = test.create()
        await operation.initialize()
        expect(operation.getSnapshot().state).toStrictEqual({
            status: 'accepted',
            result: result(),
        })
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
        await operation.retry()
        await operation.handleConfirm()
        expect(test.fetchMock).toHaveBeenCalledTimes(1)
        expect(test.fetchMock.mock.calls[0]?.[1]?.method).toBe('GET')
        expect(test.newKey).not.toHaveBeenCalled()
    })

    it.each(['invalid', 'wrong-seat', 'wrong-snapshot'])(
        'не завершает восстановление по ошибочному GET: %s',
        async (failure) => {
            const test = setup()
            test.save()
            const item = seat(true)

            if (failure === 'wrong-seat') {
                item.registrationId = otherId
            }

            if (failure === 'wrong-snapshot') {
                item.cancellation!.registrationId = otherId
            }

            test.fetchMock.mockResolvedValueOnce(
                Response.json(failure === 'invalid' ? {} : { registration: item }),
            )
            const operation = test.create()
            await operation.initialize()
            expect(operation.getSnapshot().state.status).toBe('unknown')
            expect(operation.getSnapshot().refreshStatus).toBe('failed')
            expect(test.values.has(cancellationOperationContextKey)).toBe(true)
        },
    )

    it.each(['getter', 'read', 'write'])(
        'предупреждает о недоступном storage %s и сохраняет повтор в памяти',
        async (failure) => {
            const test = setup()

            if (failure === 'read') {
                test.storage.getItem.mockImplementation(() => {
                    throw new Error('denied')
                })
            }

            if (failure === 'write') {
                test.storage.setItem.mockImplementation(() => {
                    throw new Error('quota')
                })
            }

            const operation =
                failure === 'getter'
                    ? createCabinetCancellation({
                          registrationId,
                          locale: 'ru',
                          session: test.session,
                          newKey: test.newKey,
                          storage: () => {
                              throw new Error('denied')
                          },
                      })
                    : test.create()
            await operation.initialize()
            expect(operation.getSnapshot().storageAvailable).toBe(false)
            expect(test.fetchMock).not.toHaveBeenCalled()
            test.fetchMock.mockRejectedValueOnce(new Error('offline'))
            await operation.handleConfirm()
            test.fetchMock.mockResolvedValueOnce(Response.json(result()))
            await operation.retry()
            expect(
                test.fetchMock.mock.calls
                    .filter(([, options]) => options?.method === 'POST')
                    .map(([, options]) => new Headers(options?.headers).get('Idempotency-Key')),
            ).toStrictEqual([key, key])
        },
    )

    it('при отказе записи в момент подтверждения сначала предупреждает и ждёт повторного подтверждения', async () => {
        const test = setup()
        const operation = test.create()
        await operation.initialize()
        test.storage.setItem.mockImplementation(() => {
            throw new Error('quota')
        })
        await operation.handleConfirm()
        expect(test.fetchMock).not.toHaveBeenCalled()
        expect(operation.getSnapshot().state.status).toBe('idle')
        expect(operation.getSnapshot().storageAvailable).toBe(false)
        test.fetchMock.mockResolvedValueOnce(Response.json(result()))
        await operation.handleConfirm()
        expect(operation.getSnapshot().state.status).toBe('accepted')
        expect(test.newKey).toHaveBeenCalledTimes(1)
    })

    it.each([
        'cancellation_closed',
        'idempotency_key_conflict',
        'registration_not_cancellable',
        'unknown_code',
    ])('удаляет контекст после доказанного отказа %s и не создаёт новый ключ', async (code) => {
        const test = setup()
        test.fetchMock.mockResolvedValueOnce(
            Response.json({ error: { code, requestId } }, { status: 409 }),
        )
        const operation = test.create()
        await operation.initialize()
        await operation.handleConfirm()
        expect(operation.getSnapshot().state).toStrictEqual({
            status: 'rejected',
            code,
            requestId,
            reason: undefined,
        })
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
        await operation.retry()
        await operation.handleConfirm()
        expect(test.newKey).toHaveBeenCalledTimes(1)
        expect(test.fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual([
            'POST',
            'GET',
        ])
    })

    it('после reload во время Retry-After завершает отмену по GET без нового POST', async () => {
        const test = setup()
        test.save(registrationId, { retryAt: Date.parse('2026-12-03T10:00:30Z') })
        const restored = test.create()
        await restored.initialize()
        expect(test.fetchMock).not.toHaveBeenCalled()
        test.fetchMock.mockResolvedValueOnce(Response.json({ registration: seat(true) }))
        test.advance(30_000)
        await restored.tick()
        await restored.retry()
        expect(test.fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual([
            'GET',
        ])
        expect(restored.getSnapshot().state.status).toBe('accepted')
    })

    it.each(['header', 'details', 'get'])(
        'учитывает 429 %s, сохраняет ключ и срок при reload и перечитывает место перед повтором',
        async (source) => {
            const test = setup()
            const limited = () =>
                Response.json(
                    {
                        error: {
                            code: 'rate_limited',
                            details: { retry_after: source === 'header' ? 100 : 30 },
                        },
                    },
                    { status: 429, headers: source === 'header' ? { 'Retry-After': '30' } : {} },
                )

            if (source === 'get') {
                test.save()
            }

            test.fetchMock.mockResolvedValueOnce(limited())

            const operation = test.create()
            await operation.initialize()

            if (source !== 'get') {
                await operation.handleConfirm()
            }

            expect(operation.getSnapshot().waiting).toBe(true)
            expect(operation.getSnapshot().retryAt).toBe(Date.parse('2026-12-03T10:00:30Z'))
            await operation.retry()
            await operation.refresh()
            const reloaded = test.create()
            await reloaded.initialize()
            await reloaded.retry()
            expect(test.fetchMock).toHaveBeenCalledTimes(1)
            test.advance(30_000)
            await reloaded.tick()
            expect(reloaded.getSnapshot().waiting).toBe(false)
            expect(test.fetchMock.mock.calls[1]?.[1]?.method).toBe('GET')
            test.fetchMock.mockResolvedValueOnce(Response.json(result()))
            await reloaded.retry()
            expect(test.fetchMock.mock.calls[2]?.[1]?.headers).toStrictEqual({
                'Idempotency-Key': key,
                'x-participant-owner-id': ownerUserId,
            })
            expect(test.values.has(cancellationOperationContextKey)).toBe(false)
        },
    )

    it.each(['date', 'invalid', 'absent'])(
        'обрабатывает Retry-After %s с приоритетом заголовка и без автоматического повтора',
        async (source) => {
            const test = setup()
            const retryHeader: Record<string, string> = {}

            if (source === 'date') {
                retryHeader['Retry-After'] = 'Thu, 03 Dec 2026 10:00:20 GMT'
            }

            if (source === 'invalid') {
                retryHeader['Retry-After'] = 'invalid'
            }

            test.fetchMock.mockResolvedValueOnce(
                Response.json(
                    {
                        error: {
                            code: 'rate_limited',
                            details: source === 'absent' ? {} : { retry_after: 40 },
                        },
                    },
                    {
                        status: 429,
                        headers: retryHeader,
                    },
                ),
            )
            const operation = test.create()
            await operation.initialize()
            await operation.handleConfirm()
            expect(operation.getSnapshot().retryAt).toBe(
                source === 'absent'
                    ? null
                    : Date.parse(`2026-12-03T10:00:${source === 'date' ? '20' : '40'}Z`),
            )
            expect(test.values.has(cancellationOperationContextKey)).toBe(true)
            expect(test.fetchMock).toHaveBeenCalledTimes(1)

            if (source === 'absent') {
                test.fetchMock.mockResolvedValueOnce(Response.json(result()))
                await operation.retry()
            }

            expect(operation.getSnapshot().state.status).toBe(
                source === 'absent' ? 'accepted' : 'limited',
            )
        },
    )

    it('восстанавливает доступный сохранённый ключ, даже если проверочная запись storage уже запрещена', async () => {
        const test = setup()
        test.save()
        test.storage.setItem.mockImplementation(() => {
            throw new Error('read only')
        })
        const operation = test.create()
        await operation.initialize()
        expect(operation.getSnapshot().storageAvailable).toBe(false)
        expect(operation.getSnapshot().state.status).toBe('unknown')
        test.fetchMock.mockResolvedValueOnce(Response.json(result()))
        await operation.retry()
        expect(test.newKey).not.toHaveBeenCalled()
        expect(test.fetchMock.mock.calls[1]?.[1]?.headers).toStrictEqual({
            'Idempotency-Key': key,
            'x-participant-owner-id': ownerUserId,
        })
    })

    it('сохраняет подтверждённый итог, если storage перестал разрешать удаление контекста', async () => {
        const test = setup()
        const operation = test.create()
        await operation.initialize()
        test.storage.removeItem.mockImplementation(() => {
            throw new Error('denied')
        })
        test.fetchMock.mockResolvedValueOnce(Response.json(result()))
        await operation.handleConfirm()
        expect(operation.getSnapshot().state.status).toBe('accepted')
        expect(operation.getSnapshot().storageAvailable).toBe(false)
        await operation.retry()
        expect(test.fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual([
            'POST',
        ])
    })

    it('сохраняет успех и очищает контекст, даже если следующий GET не удался', async () => {
        const test = setup()
        test.fetchMock
            .mockResolvedValueOnce(Response.json(result()))
            .mockRejectedValueOnce(new Error('offline'))
        const operation = test.create()
        await operation.initialize()
        await operation.handleConfirm()
        expect(operation.getSnapshot().state.status).toBe('accepted')
        await operation.refresh()
        expect(operation.getSnapshot().refreshStatus).toBe('failed')
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
    })

    it.each(['json', 'key', 'pending', 'extra', 'owner'])(
        'отбрасывает невалидный контекст %s без запроса и повторного использования ключа',
        async (failure) => {
            const test = setup()
            const changes: Record<string, Record<string, unknown>> = {
                key: { key: 'invalid' },
                pending: { pending: false },
                extra: { email: 'private@example.test' },
            }
            test.save(registrationId, changes[failure] ?? {})

            if (failure === 'json') {
                test.values.set(cancellationOperationContextKey, '{')
            }

            if (failure === 'owner') {
                test.values.set(
                    cancellationOperationContextKey,
                    test.values.get(cancellationOperationContextKey)!.replace(ownerUserId, otherId),
                )
            }

            const operation = test.create()
            await operation.initialize()
            expect(operation.getSnapshot().state.status).toBe('idle')
            expect(operation.getSnapshot().storageAvailable).toBe(true)
            expect(test.fetchMock).not.toHaveBeenCalled()
            expect(test.values.has(cancellationOperationContextKey)).toBe(false)
        },
    )

    it('не переносит ключ на другое место и сохраняет независимый неизвестный контекст после итога соседнего', async () => {
        const test = setup()
        test.save(otherId)
        const freshKey = '019b1000-0000-7000-8000-000000000007'
        test.newKey.mockReturnValueOnce(freshKey)
        const operation = test.create()
        await operation.initialize()
        expect(test.fetchMock).not.toHaveBeenCalled()
        test.fetchMock.mockResolvedValueOnce(Response.json(result()))
        await operation.handleConfirm()
        expect(test.newKey).toHaveBeenCalledTimes(1)
        expect(new Headers(test.fetchMock.mock.calls[0]?.[1]?.headers).get('Idempotency-Key')).toBe(
            freshKey,
        )
        expect(JSON.parse(test.values.get(cancellationOperationContextKey)!)).toStrictEqual({
            ownerUserId,
            cancellations: [{ registrationId: otherId, key, pending: true, retryAt: null }],
        })
    })
})

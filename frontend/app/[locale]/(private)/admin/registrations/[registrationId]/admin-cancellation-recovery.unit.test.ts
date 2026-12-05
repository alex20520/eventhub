import type {
    CancelRegistrationResponse,
    ManagementParticipants,
    RegistrationHistoryPage,
} from '@repo/api'

import type { ParticipantSessionAccess } from '#/modules/participant-session/session-context'

import { QueryClient, QueryObserver } from '@tanstack/react-query'
import { describe, expect, it, vi } from 'vitest'

import {
    acceptManagementCancellation,
    cancelledRegistration,
} from '#/modules/management/accept-cancellation'
import {
    cancellationOperationContextKey,
    reconcileParticipantOperationOwner,
} from '#/modules/participant-session/operation-context'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { createCabinetCancellation } from '#/modules/registration/cancellation/recovery'
import { readAdminRecovery } from '@/[locale]/(private)/admin/registrations/[registrationId]/admin-cancellation-reads'

vi.mock(
    '#/modules/registration/cancellation/action',
    async () => import('#/tests/mocks/cancel-registration-action'),
)

const owner = '019b1000-0000-7000-8000-000000000001'
const otherOwner = '019b1000-0000-7000-8000-000000000002'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const key = '019b1000-0000-7000-8000-000000000005'

const result: CancelRegistrationResponse = {
    cancellation: {
        cancellationId: '019b1000-0000-7000-8000-000000000006',
        registrationId,
        groupId,
        status: 'cancelled',
        actorId: owner,
        cancelledAt: '2026-12-01T10:00:00Z',
        startsAtAtCancellation: '2099-12-01T10:00:00Z',
        refundWindow: 'at_or_before_24h',
    },
    financial: { status: 'not_required', reason: 'free_seat', payments: [], refunds: [] },
    refunds: [],
}

function history(): RegistrationHistoryPage {
    return {
        registration: {
            registrationId,
            groupId,
            eventId: 'event',
            isGroupAuthor: false,
            participant: { name: 'Participant', email: 'participant@example.test' },
            event: {
                title: 'Event',
                url: '/event',
                startsAt: '2099-12-01T10:00:00Z',
                endsAt: null,
                timezone: 'UTC',
                published: true,
                lastReschedule: null,
            },
            status: 'confirmed',
            createdAt: '2026-12-01T09:00:00Z',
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
                    allowed: true,
                    reason: null,
                    cutoffAt: '2099-12-01T09:45:00Z',
                    financialConsequence: {
                        status: 'not_required',
                        reason: 'free_seat',
                        amountMinor: 0,
                        currency: null,
                    },
                },
            },
        },
        timeline: [],
        pagination: { page: 1, pageSize: 20, totalItems: 0 },
    }
}

function participants(): ManagementParticipants {
    const { registration } = history()
    return {
        event: {
            ...registration.event,
            eventId: 'event',
            capacity: 10,
            occupiedSeats: 2,
            availability: {
                canRegister: true,
                availableSeats: 8,
                reason: null,
                calculatedAt: '2026-12-01T09:00:00Z',
            },
            warning: null,
            features: { occupancySummaryAvailable: false },
        },
        calculatedAt: '2026-12-01T09:00:00Z',
        pagination: { page: 1, pageSize: 20, totalItems: 2 },
        items: [registrationId, groupId].map((id) => ({
            registrationId: id,
            groupId,
            eventId: 'event',
            participantName: 'Participant',
            participantEmail: 'participant@example.test',
            status: 'confirmed',
            createdAt: registration.createdAt,
            holdExpiresAt: null,
            amountMinor: 0,
            currency: null,
            financial: null,
            payment: [],
            refund: [],
            actions: { cancel: registration.actions.cancel },
        })),
    }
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
    vi.stubGlobal('sessionStorage', storage)
    const fetch = vi
        .fn<typeof globalThis.fetch>()
        .mockImplementation(async () => Response.json(history()))
    vi.stubGlobal('fetch', fetch)
    let currentOwner = owner
    const session: ParticipantSessionAccess = {
        ownerUserId: owner,
        runProtected: async (expected, operation) =>
            currentOwner === expected ? operation() : null,
        runAction: async (expected, operation) => {
            if (currentOwner !== expected) {
                return null
            }

            const response = await operation()
            return currentOwner === expected ? response : null
        },
    }
    const newKey = vi.fn(() => key)
    const create = (access = session) =>
        createCabinetCancellation({
            locale: 'ru',
            registrationId,
            session: access,
            readRecovery: readAdminRecovery,
            storage: () => storage,
            newKey,
        })
    return {
        values,
        storage,
        fetch,
        session,
        newKey,
        create,
        switchOwner: () => {
            currentOwner = otherOwner
            reconcileParticipantOperationOwner(otherOwner)
        },
    }
}

describe('Восстановление административной отмены', () => {
    it('блокирует двойной клик, сохраняет UUID до команды и после reload читает history перед явным повтором', async () => {
        const test = setup()
        const response = Promise.withResolvers<Response>()
        test.fetch.mockImplementationOnce(async () => {
            expect(JSON.parse(test.values.get(cancellationOperationContextKey)!)).toStrictEqual({
                ownerUserId: owner,
                cancellations: [{ registrationId, key, pending: true, retryAt: null }],
            })
            return response.promise
        })
        const operation = test.create()
        await operation.initialize()
        const sending = operation.handleConfirm()
        await Promise.all([operation.handleConfirm(), operation.retry()])
        expect(test.fetch).toHaveBeenCalledTimes(1)
        response.reject(new Error('response lost'))
        await sending
        expect(operation.getSnapshot().state.status).toBe('unknown')
        test.fetch.mockClear()
        const reloaded = test.create()
        await reloaded.initialize()
        expect(test.fetch).toHaveBeenCalledTimes(1)
        expect(test.fetch.mock.calls[0]?.[0]).toBe(
            `/api/participant/management-registrations/${registrationId}/history?locale=ru&page=1`,
        )
        expect(test.fetch.mock.calls[0]?.[1]?.method).toBe('GET')
        test.fetch.mockResolvedValueOnce(Response.json(result))
        await reloaded.retry()
        expect(test.fetch.mock.calls[1]?.[1]).toMatchObject({
            method: 'POST',
            headers: { 'Idempotency-Key': key, 'x-participant-owner-id': owner },
        })
        expect(test.fetch.mock.calls[1]?.[1]?.body).toBeUndefined()
        expect(test.newKey).toHaveBeenCalledTimes(1)
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
    })

    it('запрещает повтор до успешного GET и восстанавливает отменённое место без POST', async () => {
        const test = setup()
        test.values.set(
            cancellationOperationContextKey,
            JSON.stringify({
                ownerUserId: owner,
                cancellations: [{ registrationId, key, pending: true, retryAt: null }],
            }),
        )
        test.fetch.mockRejectedValueOnce(new Error('offline'))
        const operation = test.create()
        await operation.initialize()
        await operation.retry()
        expect(test.fetch).toHaveBeenCalledTimes(1)
        test.fetch.mockResolvedValueOnce(
            Response.json({
                ...history(),
                registration: cancelledRegistration(history().registration, result),
            }),
        )
        await operation.refresh()
        await operation.retry()
        expect(operation.getSnapshot().state).toStrictEqual({ status: 'accepted', result })
        expect(test.fetch.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
    })

    it('удаляет контекст при смене аккаунта и игнорирует запоздалый результат старой сессии', async () => {
        const test = setup()
        const response = Promise.withResolvers<Response>()
        test.fetch.mockReturnValueOnce(response.promise)
        const operation = test.create()
        await operation.initialize()
        const sending = operation.handleConfirm()
        test.switchOwner()
        const other = test.create({ ...test.session, ownerUserId: otherOwner })
        await other.initialize()
        expect(other.getSnapshot().state.status).toBe('idle')
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
        response.resolve(Response.json(result))
        await sending
        await operation.retry()
        expect(operation.getSnapshot().state.status).not.toBe('accepted')
        expect(test.fetch).toHaveBeenCalledTimes(1)
        expect(test.values.has(cancellationOperationContextKey)).toBe(false)
    })

    it('предупреждает при отказе storage до POST и сохраняет прежний ключ в памяти', async () => {
        const test = setup()
        const operation = test.create()
        await operation.initialize()
        test.storage.setItem.mockImplementation(() => {
            throw new Error('quota')
        })
        await operation.handleConfirm()
        expect(operation.getSnapshot().storageAvailable).toBe(false)
        expect(test.fetch).not.toHaveBeenCalled()
        test.fetch.mockRejectedValueOnce(new Error('response lost'))
        await operation.handleConfirm()
        test.fetch.mockResolvedValueOnce(Response.json(result))
        await operation.retry()
        const posts = test.fetch.mock.calls.filter(([, options]) => options?.method === 'POST')
        expect(posts).toHaveLength(2)
        expect(
            posts.map(([, options]) => new Headers(options?.headers).get('Idempotency-Key')),
        ).toStrictEqual([key, key])
        expect(test.newKey).toHaveBeenCalledTimes(1)
    })
})

describe('Обновление после принятой отмены', () => {
    it.each(['late', 'error'] as const)(
        'сохраняет отмену при старом GET и ошибке обновления: %s',
        async (failure) => {
            const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
            const historyKey = participantKeys.registrationHistory(owner, 'ru', registrationId, 1)
            const listKey = participantKeys.managementParticipants(
                owner,
                'admin',
                'ru',
                'event',
                1,
                'confirmed',
            )
            const allKey = participantKeys.managementParticipants(
                owner,
                'admin',
                'ru',
                'event',
                1,
                'all',
            )
            const otherKey = participantKeys.managementParticipants(
                otherOwner,
                'admin',
                'ru',
                'event',
                1,
                'confirmed',
            )
            client.setQueryData(historyKey, history())

            for (const queryKey of [listKey, allKey, otherKey]) {
                client.setQueryData(queryKey, participants())
            }

            const pending = Promise.withResolvers<RegistrationHistoryPage>()
            const reading = client.query({
                queryKey: historyKey,
                queryFn: async () => pending.promise,
            })
            const pendingList = Promise.withResolvers<ManagementParticipants>()
            const readingList = client.query({
                queryKey: listKey,
                queryFn: async () => pendingList.promise,
            })
            const failed = vi.fn(async () => {
                throw new Error('offline')
            })
            const observer = new QueryObserver(client, {
                queryKey: listKey,
                queryFn: failed,
                retry: false,
                staleTime: Infinity,
            })
            const unsubscribe = observer.subscribe(() => undefined)
            await acceptManagementCancellation(client, owner, 'event', result)

            if (failure === 'late') {
                pending.resolve(history())
                pendingList.resolve(participants())
            } else {
                pending.reject(new Error('old error'))
                pendingList.reject(new Error('old error'))
            }

            await Promise.all([reading.catch(() => undefined), readingList.catch(() => undefined)])
            expect(
                client.getQueryData<RegistrationHistoryPage>(historyKey)?.registration.cancellation,
            ).toStrictEqual(result.cancellation)
            expect(
                client.getQueryData<RegistrationHistoryPage>(historyKey)?.registration.financial,
            ).toStrictEqual(result.financial)
            const list = client.getQueryData<ManagementParticipants>(listKey)!
            expect(list.items.map((item) => item.registrationId)).toStrictEqual([groupId])
            expect(list.pagination.totalItems).toBe(2)
            expect(list.event.occupiedSeats).toBe(2)
            expect(client.getQueryState(listKey)?.status).toBe('error')
            expect(client.getQueryData<ManagementParticipants>(allKey)?.items[0]?.status).toBe(
                'cancelled',
            )
            expect(client.getQueryData<ManagementParticipants>(otherKey)?.items[0]?.status).toBe(
                'confirmed',
            )
            expect(failed).toHaveBeenCalledTimes(1)
            unsubscribe()
            client.clear()
        },
    )

    it('обновляет активные карточку, confirmed и счётчики только ответами GET', async () => {
        const client = new QueryClient()
        const listKey = participantKeys.managementParticipants(
            owner,
            'admin',
            'ru',
            'event',
            1,
            'confirmed',
        )
        const historyKey = participantKeys.registrationHistory(owner, 'ru', registrationId, 1)
        const eventsKey = participantKeys.managementEvents(owner, 'admin', 'ru', 1)
        const list = participants()
        const updatedList = {
            ...list,
            items: list.items.slice(1),
            pagination: { ...list.pagination, totalItems: 1 },
            event: { ...list.event, occupiedSeats: 1 },
        }
        const updatedHistory = {
            ...history(),
            registration: cancelledRegistration(history().registration, result),
        }
        const responses = [
            [historyKey, history(), updatedHistory],
            [listKey, list, updatedList],
            [eventsKey, { occupiedSeats: 2 }, { occupiedSeats: 1 }],
        ] as const
        const reads = vi.fn()
        const unsubscribes = responses.map(([queryKey, before, after]) => {
            client.setQueryData(queryKey, before)
            return new QueryObserver<unknown>(client, {
                queryKey,
                staleTime: Infinity,
                queryFn: async () => {
                    reads(queryKey)
                    return after
                },
            }).subscribe(() => undefined)
        })
        await acceptManagementCancellation(client, owner, 'event', result)
        expect(client.getQueryData(listKey)).toStrictEqual(updatedList)
        expect(client.getQueryData(historyKey)).toStrictEqual(updatedHistory)
        expect(client.getQueryData(eventsKey)).toStrictEqual({ occupiedSeats: 1 })
        expect(reads).toHaveBeenCalledTimes(3)

        for (const unsubscribe of unsubscribes) {
            unsubscribe()
        }

        client.clear()
    })
})

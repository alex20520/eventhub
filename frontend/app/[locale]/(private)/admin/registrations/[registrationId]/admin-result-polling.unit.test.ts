import type { CancellationPayment, MyRegistrationItem, RegistrationHistoryPage } from '@repo/api'

import { QueryClient, QueryObserver } from '@tanstack/react-query'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'

import { participantKeys } from '#/modules/participant-session/query-keys'
import {
    hasPendingAdminResult,
    observeAdminResult,
} from '@/[locale]/(private)/admin/registrations/[registrationId]/admin-result-polling'

type Snapshot = 'forbidden' | 'missing' | RegistrationHistoryPage

const key = participantKeys.registrationHistory('admin', 'ru', 'seat', 2)
const payment: CancellationPayment = {
    paymentId: 'payment',
    status: 'succeeded',
    amountMinor: 100,
    currency: 'RUB',
    capturedAt: '2026-12-01T10:00:00Z',
    accountedAt: '2026-12-01T10:00:01Z',
    signedSuccessReceivedAt: '2026-12-01T10:00:01Z',
    reviewStatus: 'not_required',
}

function snapshot(
    financial: NonNullable<MyRegistrationItem['financial']>['status'] = 'refund_pending',
): RegistrationHistoryPage {
    return {
        registration: {
            registrationId: 'seat',
            groupId: 'group',
            eventId: 'event',
            isGroupAuthor: false,
            participant: { name: 'Participant', email: 'participant@example.test' },
            event: {
                title: 'Event',
                url: '/event',
                startsAt: '2026-12-12T10:00:00Z',
                endsAt: null,
                timezone: 'UTC',
                published: true,
                lastReschedule: null,
            },
            status: 'cancelled',
            createdAt: '2026-12-01T10:00:00Z',
            holdExpiresAt: null,
            amountMinor: 100,
            currency: 'RUB',
            cancellation: null,
            financial: { status: financial, reason: null, payments: [], refunds: [] },
            payment: [payment],
            refund: null,
            actions: {
                pay: null,
                cancel: {
                    allowed: false,
                    reason: 'cancelled',
                    cutoffAt: '2026-12-12T09:45:00Z',
                    financialConsequence: null,
                },
            },
        },
        pagination: { page: 2, pageSize: 20, totalItems: 21 },
        timeline: [],
    }
}

class Visibility extends EventTarget {
    visibilityState: DocumentVisibilityState = 'visible'

    set(state: DocumentVisibilityState) {
        this.visibilityState = state
        this.dispatchEvent(new Event('visibilitychange'))
    }
}

const cleanups: (() => void)[] = []

function setup(read = vi.fn<() => Promise<Snapshot>>(async () => snapshot())) {
    const client = new QueryClient()
    const visibility = new Visibility()
    const focus = new EventTarget()
    const observer = new QueryObserver(client, {
        queryKey: key,
        queryFn: async ({ signal }) => {
            // Чтение signal включает отмену и отбрасывание позднего результата React Query.
            void signal.aborted
            return read()
        },
        initialData: snapshot(),
        staleTime: Infinity,
        retry: false,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
    })
    const unsubscribe = observer.subscribe(() => undefined)
    const stop = observeAdminResult(client, key, visibility, focus)
    cleanups.push(() => {
        stop()
        unsubscribe()
        client.clear()
    })
    return { client, visibility, focus, read, stop }
}

beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-12-05T10:00:00Z'))
})

afterEach(() => {
    for (const cleanup of cleanups.splice(0)) {
        cleanup()
    }

    vi.useRealTimers()
})

it('последовательные GET: ровно 3 секунды от завершения долгого ответа, без параллельных чтений', async () => {
    const pending = Promise.withResolvers<Snapshot>()
    const { read } = setup(vi.fn(async () => pending.promise))
    await vi.advanceTimersByTimeAsync(2999)
    expect(read).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1)
    expect(read).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(8000)
    expect(read).toHaveBeenCalledTimes(1)
    pending.resolve(snapshot())
    await vi.advanceTimersByTimeAsync(0)
    await vi.advanceTimersByTimeAsync(2999)
    expect(read).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(read).toHaveBeenCalledTimes(2)
})

it('лимит 60 секунд: затем только ручной GET, возврат начинает новый ограниченный цикл', async () => {
    const { client, focus, read, visibility } = setup()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(read).toHaveBeenCalledTimes(19)
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(19)
    await client.refetchQueries({ queryKey: key })
    expect(read).toHaveBeenCalledTimes(20)
    await vi.advanceTimersByTimeAsync(6000)
    expect(read).toHaveBeenCalledTimes(20)
    visibility.set('hidden')
    await vi.advanceTimersByTimeAsync(120_000)
    visibility.set('visible')
    focus.dispatchEvent(new Event('focus'))
    await vi.advanceTimersByTimeAsync(0)
    expect(read).toHaveBeenCalledTimes(21)
    await vi.advanceTimersByTimeAsync(3000)
    expect(read).toHaveBeenCalledTimes(22)
})

it('скрытие и уход отменяют GET; поздний ответ не восстанавливает снимок и таймер', async () => {
    const late = Promise.withResolvers<Snapshot>()
    const read = vi
        .fn<() => Promise<Snapshot>>()
        .mockReturnValueOnce(late.promise)
        .mockResolvedValue(snapshot('refunded'))
    const { client, stop, visibility } = setup(read)
    await vi.advanceTimersByTimeAsync(1500)
    visibility.set('hidden')
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).not.toHaveBeenCalled()
    visibility.set('visible')
    expect(read).toHaveBeenCalledTimes(1)
    visibility.set('hidden')
    late.resolve(snapshot('refund_failed'))
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(1)
    expect(client.getQueryData<RegistrationHistoryPage>(key)?.registration.financial?.status).toBe(
        'refund_pending',
    )
    visibility.set('visible')
    await vi.advanceTimersByTimeAsync(0)
    expect(read).toHaveBeenCalledTimes(2)
    stop()
    visibility.set('hidden')
    visibility.set('visible')
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(2)
})

it('окончательный результат обновляет карточку и историю без новых автоматических GET', async () => {
    const final = snapshot('refunded')
    final.timeline = [
        {
            kind: 'refund',
            historyId: 'refund:final',
            occurredAt: '2026-12-05T10:00:03Z',
            operationId: 'refund',
            fromStatus: 'reserved',
            toStatus: 'succeeded',
            actorId: null,
            capturedAt: null,
            receivedAt: null,
            amountMinor: '100',
            reason: null,
        },
    ]
    const { client, focus, read } = setup(vi.fn(async () => final))
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(1)
    expect(client.getQueryData(key)).toStrictEqual(final)
    expect(final.registration.status).toBe('cancelled')
    focus.dispatchEvent(new Event('blur'))
    focus.dispatchEvent(new Event('focus'))
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(2)
})

it('долгое чтение за границей 60 секунд не продлевает цикл, уход отбрасывает запоздалый результат', async () => {
    const late = Promise.withResolvers<Snapshot>()
    const { client, read, stop } = setup(vi.fn(async () => late.promise))
    await vi.advanceTimersByTimeAsync(70_000)
    expect(read).toHaveBeenCalledTimes(1)
    late.resolve(snapshot())
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(1)

    const afterLeave = Promise.withResolvers<Snapshot>()
    read.mockReturnValueOnce(afterLeave.promise)
    const manual = client.refetchQueries({ queryKey: key })
    stop()
    afterLeave.resolve(snapshot('refunded'))
    await manual
    expect(client.getQueryData<RegistrationHistoryPage>(key)?.registration.financial?.status).toBe(
        'refund_pending',
    )
    await vi.advanceTimersByTimeAsync(90_000)
    expect(read).toHaveBeenCalledTimes(2)
})

it.each([401, 403, 404, 429, 503, 'network'] as const)(
    'ошибка %s останавливает цикл; возврат выполняет один GET и может начать новый цикл',
    async (status) => {
        const read = vi
            .fn<() => Promise<Snapshot>>()
            .mockImplementationOnce(async () => {
                if (status === 403) {
                    return 'forbidden'
                }

                if (status === 404) {
                    return 'missing'
                }

                throw new Error(String(status))
            })
            .mockResolvedValue(snapshot())
        const { client, visibility } = setup(read)
        await vi.advanceTimersByTimeAsync(90_000)
        expect(read).toHaveBeenCalledTimes(1)
        await client.refetchQueries({ queryKey: key })
        await vi.advanceTimersByTimeAsync(6000)
        expect(read).toHaveBeenCalledTimes(2)
        visibility.set('hidden')
        visibility.set('visible')
        await vi.advanceTimersByTimeAsync(0)
        expect(read).toHaveBeenCalledTimes(3)
        await vi.advanceTimersByTimeAsync(3000)
        expect(read).toHaveBeenCalledTimes(4)
    },
)

it.each(['created', 'pending', 'uncertain', 'succeeded'] as const)(
    'ожидает результат платежа %s до его учёта',
    (status) => {
        const data = snapshot('not_required')
        data.registration.payment = [{ ...payment, status, accountedAt: null }]
        expect(hasPendingAdminResult(data)).toBe(true)
        data.registration.payment[0]!.accountedAt = payment.accountedAt
        expect(hasPendingAdminResult(data)).toBe(false)
    },
)

it('ожидает сверку и операции возврата, но не ждёт не начатую оплату или завершённую ошибку', () => {
    const data = snapshot('awaiting_reconciliation')
    expect(hasPendingAdminResult(data)).toBe(true)
    data.registration.financial = null

    for (const reviewStatus of ['open', 'refund_pending'] as const) {
        data.registration.payment = [{ ...payment, reviewStatus }]
        expect(hasPendingAdminResult(data)).toBe(true)
    }

    data.registration.payment = [payment]

    for (const status of ['reserved', 'uncertain', 'succeeded', 'failed'] as const) {
        data.registration.refund = [
            {
                refundId: 'refund',
                paymentId: 'payment',
                amountMinor: 100,
                currency: 'RUB',
                reason: 'cancelled_share',
                status,
            },
        ]
        expect(hasPendingAdminResult(data)).toBe(status === 'reserved' || status === 'uncertain')
    }

    data.registration.refund = null
    data.registration.payment = null
    data.registration.status = 'pending_payment'
    expect(hasPendingAdminResult(data)).toBe(false)
    expect(hasPendingAdminResult('forbidden')).toBe(false)
})

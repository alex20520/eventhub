import type { MyRegistrationGroupResponse } from '@repo/api'

import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { parseDetail } from '#/modules/cabinet/detail'
import { eventPrice } from '#/modules/events/price'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import {
    groupData,
    groupId,
    ownerUserId,
    payment,
    paymentId,
} from '@/[locale]/(private)/cabinet/_components/payment-result-test-data'

afterEach(() => vi.useRealTimers())

function reader(
    locale: 'en' | 'ru',
    initialData: MyRegistrationGroupResponse | undefined,
    owner = ownerUserId,
) {
    return (
        <StrictMode>
            <ParticipantSessionContext value={testSession(owner)}>
                <TestQuerySnapshot
                    queryKey={participantKeys.detail(owner, 'event', locale, groupId)}
                    data={initialData && parseDetail(initialData, 'event', groupId)}
                >
                    <CabinetDetailReader
                        kind="event"

                        resourceId={groupId}
                        locale={locale}
                        paymentReturn
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext>
        </StrictMode>
    )
}

it('останавливает цикл на 60-й секунде и учитывает срок 429 при повторе после ошибки и фокусе', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
    const pending = groupData(true)

    for (const seat of pending.group.seats) {
        seat.status = 'cancelled'
        seat.financial = { status: 'refund_pending', reason: null, payments: [], refunds: [] }
    }

    const request = vi.fn<typeof fetch>().mockImplementation(async () => Response.json(pending))
    vi.stubGlobal('fetch', request)
    const screen = await render(reader('ru', pending))
    const button = screen.getByRole('button', {
        name: getMessages('ru').cabinet.retryRead,
        exact: true,
    })
    expect(button.elements()).toHaveLength(0)

    for (let reads = 1; reads <= 19; reads++) {
        await vi.advanceTimersByTimeAsync(3100)
        expect(request).toHaveBeenCalledTimes(reads)
    }

    // Последнее чтение завершилось перед минутной границей. Его ответ всё ещё требует сверки.
    await vi.advanceTimersByTimeAsync(1100)
    expect(request).toHaveBeenCalledTimes(19)
    await vi.advanceTimersByTimeAsync(6000)
    expect(request).toHaveBeenCalledTimes(19)

    request.mockResolvedValueOnce(
        Response.json(
            { error: { code: 'rate_limited', details: { retry_after: 12 } } },
            { status: 429 },
        ),
    )
    globalThis.dispatchEvent(new Event('focus'))
    await vi.advanceTimersByTimeAsync(1)
    expect(screen.getByRole('alert').element().textContent).toContain(
        getMessages('ru').cabinet.readRateLimited,
    )
    expect(button.element().getAttribute('aria-disabled')).toBe('true')
    globalThis.dispatchEvent(new Event('focus'))
    await vi.advanceTimersByTimeAsync(11_998)
    expect(request).toHaveBeenCalledTimes(20)
    await vi.advanceTimersByTimeAsync(2)
    await expect.element(button).toBeEnabled()
    ;(button.element() as HTMLButtonElement).click()
    await vi.advanceTimersByTimeAsync(1)
    expect(request).toHaveBeenCalledTimes(21)
    expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
    await screen.unmount()
})

it('при возврате на вкладку делает один GET и начинает новый цикл без перекрытия запросов', async () => {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
    const pending = groupData(true)

    for (const seat of pending.group.seats) {
        seat.status = 'pending_payment'
        seat.payment = null
    }

    const visibility = vi.spyOn(document, 'visibilityState', 'get')
    const slowRead = Promise.withResolvers<Response>()
    const request = vi
        .fn<typeof fetch>()
        .mockReturnValueOnce(slowRead.promise)
        .mockImplementation(async () => Response.json(pending))
    vi.stubGlobal('fetch', request)
    const screen = await render(reader('ru', pending))

    visibility.mockReturnValue('hidden')
    document.dispatchEvent(new Event('visibilitychange', { bubbles: true }))
    await vi.advanceTimersByTimeAsync(70_000)
    expect(request).not.toHaveBeenCalled()

    visibility.mockReturnValue('visible')
    document.dispatchEvent(new Event('visibilitychange', { bubbles: true }))
    globalThis.dispatchEvent(new Event('focus'))
    await vi.advanceTimersByTimeAsync(9000)
    expect(request).toHaveBeenCalledTimes(1)

    slowRead.resolve(Response.json(pending))
    await vi.advanceTimersByTimeAsync(1)
    expect(
        screen.getByRole('button', { name: getMessages('ru').cabinet.retryRead }).elements(),
    ).toHaveLength(0)
    await vi.advanceTimersByTimeAsync(3100)
    expect(request).toHaveBeenCalledTimes(2)
    await screen.unmount()
    await vi.advanceTimersByTimeAsync(6000)
    expect(request).toHaveBeenCalledTimes(2)
    expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
})

describe.each(['ru', 'en'] as const)('Каноническое чтение после возврата платежа: %s', (locale) => {
    const labels = getMessages(locale)
    const { states } = labels.status

    it('в StrictMode сохраняет серверные данные при отложенном GET и сетевой ошибке; повтор получает итог', async () => {
        const initial = groupData(true)

        for (const seat of initial.group.seats) {
            seat.status = 'pending_payment'
            seat.payment = null
        }

        let finish!: (response: Response) => void
        const request = vi
            .fn<typeof fetch>()
            .mockImplementationOnce(
                async () =>
                    new Promise<Response>((resolve) => {
                        finish = resolve
                    }),
            )
            .mockResolvedValueOnce(Response.json(groupData(true)))
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale, initial))
        globalThis.dispatchEvent(new Event('focus'))
        await expect.poll(() => request.mock.calls.length).toBe(1)
        expect(
            page
                .getByRole('button', { name: labels.cabinet.groupDetails.refreshing, exact: true })
                .elements(),
        ).toHaveLength(0)
        await expect.poll(() => document.querySelector('[aria-busy=true]')).not.toBeNull()
        const participants = page.getByRole('table')
        expect(participants.getByText(states.bookingPending, { exact: true }).elements()).toHaveLength(2)
        finish(new Response(null, { status: 503 }))
        await expect
            .element(page.getByRole('alert'))
            .toHaveTextContent(labels.cabinet.refreshFailed)
        expect(participants.getByText(states.bookingPending, { exact: true }).elements()).toHaveLength(2)
        page.getByRole('button', { name: labels.cabinet.retryRead, exact: true })
            .element()
            .dispatchEvent(new MouseEvent('click', { bubbles: true }))
        await expect
            .poll(() => participants.getByText(states.placeConfirmed, { exact: true }).elements().length)
            .toBe(2)
        await expect.element(page.getByRole('alert')).not.toBeInTheDocument()

        for (const [url, options] of request.mock.calls) {
            expect(url).toBe(`/api/participant/event-registrations/${groupId}?locale=${locale}`)
            expect(options).toMatchObject({
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'x-participant-owner-id': ownerUserId },
            })
        }

        expect(request).toHaveBeenCalledTimes(2)
        await screen.unmount()
    })

    it('удаляет прежние данные после корректного 404 и не возвращает их при смене владельца', async () => {
        const missing = () =>
            Response.json(
                {
                    error: {
                        code: 'registration_group_not_found',
                        message: '',
                        details: {},
                        requestId: 'EH-REQ-000000000000000000000001',
                    },
                },
                { status: 404 },
            )
        const request = vi.fn<typeof fetch>().mockImplementation(async () => missing())
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale, groupData()))
        await expect.element(page.getByText('alpha@example.test', { exact: true })).toBeVisible()
        globalThis.dispatchEvent(new Event('focus'))
        await expect
            .element(page.getByText(labels.cabinet.unavailable, { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByText('alpha@example.test', { exact: true }))
            .not.toBeInTheDocument()
        await screen.rerender(reader(locale, undefined, '019b1000-0000-7000-8000-000000000099'))
        await expect
            .element(page.getByText('alpha@example.test', { exact: true }))
            .not.toBeInTheDocument()
        const completed = () =>
            request.mock.calls.filter(([, options]) => !options?.signal?.aborted)
        await expect.poll(() => completed().length).toBe(2)
        expect(completed()[1]![1]!.headers).toStrictEqual({
            'x-participant-owner-id': '019b1000-0000-7000-8000-000000000099',
        })
    })

    it.each([401, 503, 'malformed', 'resource', 'author'] as const)(
        'не публикует недостоверный ответ %s',
        async (failure) => {
            const foreign = groupData()

            if (failure === 'resource') {
                foreign.group.groupId = '019b1000-0000-7000-8000-000000000099'
            }

            if (failure === 'author') {
                foreign.group.isGroupAuthor = false
            }

            const response =
                typeof failure === 'number'
                    ? new Response(null, { status: failure })
                    : Response.json(failure === 'malformed' ? { group: {} } : foreign)
            const request = vi.fn<typeof fetch>().mockResolvedValue(response)
            vi.stubGlobal('fetch', request)
            await render(reader(locale, undefined))
            await expect.element(page.getByRole('alert')).toHaveTextContent(labels.cabinet.failed)
            await expect
                .element(page.getByText('alpha@example.test', { exact: true }))
                .not.toBeInTheDocument()
            expect(
                request.mock.calls.filter(([, options]) => !options?.signal?.aborted),
            ).toHaveLength(1)
        },
    )

    it.each(['resource', 'author'] as const)(
        'отклоняет начальный серверный снимок перед гидрацией: %s',
        (failure) => {
            const initial = groupData()

            if (failure === 'resource') {
                initial.group.groupId = '019b1000-0000-7000-8000-000000000099'
            } else {
                initial.group.isGroupAuthor = false
            }

            expect(() => reader(locale, initial)).toThrow('cabinet_detail_read_failed')
        },
    )

    it.each([true, false])(
        'сохраняет восстановленные и отменённые места с возвратами: published=%s',
        async (published) => {
            const initial = groupData(true)
            initial.group.event.published = published
            const cancelled = initial.group.seats[1]!
            cancelled.status = 'cancelled'
            cancelled.refund = [
                {
                    refundId: '019b1000-0000-7000-8000-000000000010',
                    paymentId,
                    status: 'uncertain',
                    reason: 'cancelled_share',
                    amountMinor: cancelled.amountMinor,
                    currency: 'RUB',
                },
            ]
            cancelled.financial = {
                status: 'refund_pending',
                reason: null,
                payments: cancelled.payment!,
                refunds: cancelled.refund,
            }
            const screen = await render(reader(locale, initial))
            await expect
                .element(
                    page
                        .getByRole('rowgroup', { name: 'Alpha', exact: true })
                        .getByText(states.placeConfirmed, { exact: true }),
                )
                .toBeVisible()
            const article = page.getByRole('rowgroup', { name: 'Beta', exact: true })
            await expect
                .element(article.getByText(states.bookingCancelled, { exact: true }))
                .toBeVisible()
            const finances = page.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
            await expect
                .element(finances.getByText(states.paymentRefundPending, { exact: true }))
                .toBeVisible()
            await expect
                .element(finances.getByText(eventPrice(cancelled, locale), { exact: true }))
                .toBeVisible()
            const done = structuredClone(initial)
            done.group.seats[1]!.refund![0]!.status = 'succeeded'
            done.group.seats[1]!.financial!.status = 'refunded'
            const request = vi.fn<typeof fetch>().mockResolvedValue(Response.json(done))
            vi.stubGlobal('fetch', request)
            globalThis.dispatchEvent(new Event('focus'))
            await expect
                .element(finances.getByText(states.paymentRefunded, { exact: true }))
                .toBeVisible()
            await expect
                .element(finances.getByText(eventPrice(cancelled, locale), { exact: true }))
                .toBeVisible()
            await expect
                .element(article.getByText(states.bookingCancelled, { exact: true }))
                .toBeVisible()
            await expect
                .element(article.getByText(states.placeConfirmed, { exact: true }))
                .not.toBeInTheDocument()
            await screen.unmount()
            expect(request).toHaveBeenCalledTimes(1)
        },
    )

    it.each(['confirmed', 'refund_pending'] as const)(
        'часы не меняют места; следующий GET показывает %s, потеря сети сохраняет итог',
        async (outcome) => {
            const boundary = Date.parse('2030-01-01T10:00:00Z')
            vi.useFakeTimers({ toFake: ['Date'], now: boundary - 1000 })
            const initial = groupData(true)

            for (const seat of initial.group.seats) {
                seat.status = 'pending_payment'
                seat.payment = null
                seat.holdExpiresAt = new Date(boundary).toISOString()
            }

            const request = vi.fn<typeof fetch>()
            vi.stubGlobal('fetch', request)
            await render(reader(locale, initial))
            const seatsTable = page.getByRole('table', { name: labels.cabinet.groupDetails.participants })
            vi.setSystemTime(boundary + 1000)
            expect(seatsTable.getByText(states.bookingPending, { exact: true }).elements()).toHaveLength(
                2,
            )
            expect(request).not.toHaveBeenCalled()
            expect(
                page
                    .getByRole('button', { name: labels.cabinet.groupDetails.refresh, exact: true })
                    .elements(),
            ).toHaveLength(0)
            const expired = structuredClone(initial)

            for (const seat of expired.group.seats) {
                seat.status = 'expired'
            }

            request.mockResolvedValueOnce(Response.json(expired))
            globalThis.dispatchEvent(new Event('focus'))
            await expect
                .poll(
                    () => seatsTable.getByText(states.bookingExpired, { exact: true }).elements().length,
                )
                .toBe(2)
            const resolved = groupData(true)

            if (outcome === 'refund_pending') {
                for (const [index, seat] of resolved.group.seats.entries()) {
                    seat.status = 'expired'
                    seat.refund = [
                        {
                            refundId: `019b1000-0000-7000-8000-00000000001${index}`,
                            paymentId,
                            status: 'reserved',
                            reason: 'capture_after_start',
                            amountMinor: seat.amountMinor,
                            currency: 'RUB',
                        },
                    ]
                    seat.financial = {
                        status: 'refund_pending',
                        reason: null,
                        payments: seat.payment!,
                        refunds: seat.refund,
                    }
                }
            }

            request.mockResolvedValueOnce(Response.json(resolved))
            globalThis.dispatchEvent(new Event('focus'))
            const resultState =
                outcome === 'confirmed' ? states.placeConfirmed : states.bookingExpired
            await expect
                .poll(() => seatsTable.getByText(resultState, { exact: true }).elements().length)
                .toBe(2)
            request.mockRejectedValueOnce(new TypeError('Failed to fetch'))
            globalThis.dispatchEvent(new Event('focus'))
            await expect
                .element(page.getByRole('alert'))
                .toHaveTextContent(labels.cabinet.refreshFailed)
            await expect
                .poll(() => seatsTable.getByText(resultState, { exact: true }).elements().length)
                .toBe(2)
            expect(request).toHaveBeenCalledTimes(3)
            expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
        },
    )

    it('опрашивает подписанный успех до подтверждения мест', async () => {
        const initial = groupData(true)

        for (const seat of initial.group.seats) {
            seat.status = 'pending_payment'
            seat.payment = [payment({ status: 'pending', accountedAt: null })]
        }

        const request = vi.fn<typeof fetch>().mockResolvedValue(Response.json(groupData(true)))
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale, initial))
        await expect
            .element(page.getByText(labels.paymentResult.waitingConfirmation, { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByText(labels.cabinet.pendingFinancialRefresh, { exact: true }))
            .not.toBeInTheDocument()
        await expect.poll(() => request.mock.calls.length, { timeout: 5000 }).toBe(1)
        await expect
            .poll(() => page.getByText(states.placeConfirmed, { exact: true }).elements().length)
            .toBe(2)
        globalThis.dispatchEvent(new Event('focus'))
        await expect.poll(() => request.mock.calls.length).toBe(2)
        await screen.unmount()
        globalThis.dispatchEvent(new Event('focus'))
        expect(request).toHaveBeenCalledTimes(2)
    })

    it.each(['open', 'refund_pending', 'awaiting_reconciliation'] as const)(
        'обновляет незавершённый финансовый итог %s даже после учёта платежа и останавливается после разрешения',
        async (state) => {
            vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
            const initial = groupData(true)

            for (const seat of initial.group.seats) {
                if (state === 'awaiting_reconciliation') {
                    seat.financial = {
                        status: state,
                        reason: null,
                        payments: seat.payment!,
                        refunds: [],
                    }
                } else {
                    seat.payment![0]!.reviewStatus = state
                }
            }

            const request = vi
                .fn<typeof fetch>()
                .mockImplementation(async () => Response.json(groupData(true)))
            vi.stubGlobal('fetch', request)
            const screen = await render(reader(locale, initial))
            expect(request).not.toHaveBeenCalled()
            await vi.advanceTimersByTimeAsync(3000)
            await expect.poll(() => request.mock.calls.length).toBe(1)
            await expect
                .element(page.getByRole('status'))
                .toHaveTextContent(labels.cabinet.groupDetails.updated)
            await vi.advanceTimersByTimeAsync(6000)
            expect(request).toHaveBeenCalledTimes(1)
            await screen.unmount()
        },
    )

    it('после полной отмены скрывает ручное обновление и не опрашивает завершённые финансы', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
        const initial = groupData(true)

        for (const seat of initial.group.seats) {
            seat.status = 'cancelled'
            seat.financial = {
                status: 'refunded',
                reason: null,
                payments: seat.payment!,
                refunds: [],
            }
        }

        const request = vi.fn<typeof fetch>().mockImplementation(async () => Response.json(initial))
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale, initial))
        expect(
            screen
                .getByRole('button', { name: labels.cabinet.groupDetails.refresh, exact: true })
                .elements(),
        ).toHaveLength(0)
        await vi.advanceTimersByTimeAsync(30_000)
        expect(request).not.toHaveBeenCalled()
        await screen.unmount()
    })

    it('после полной отмены завершает ожидающий возврат и останавливает опрос без кнопки обновления', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
        const initial = groupData(true)
        const resolved = groupData(true)

        for (const seat of initial.group.seats) {
            seat.status = 'cancelled'
            seat.financial = {
                status: 'refund_pending',
                reason: null,
                payments: seat.payment!,
                refunds: [],
            }
        }

        for (const seat of resolved.group.seats) {
            seat.status = 'cancelled'
            seat.financial = {
                status: 'refunded',
                reason: null,
                payments: seat.payment!,
                refunds: [],
            }
        }

        const request = vi
            .fn<typeof fetch>()
            .mockImplementation(async () => Response.json(resolved))
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale, initial))
        await vi.advanceTimersByTimeAsync(3000)
        await expect.poll(() => request.mock.calls.length).toBe(1)
        await expect
            .element(screen.getByText(states.paymentRefunded, { exact: true }).first())
            .toBeVisible()
        expect(
            screen
                .getByRole('button', { name: labels.cabinet.groupDetails.refresh, exact: true })
                .elements(),
        ).toHaveLength(0)
        await vi.advanceTimersByTimeAsync(30_000)
        expect(request).toHaveBeenCalledTimes(1)
        await screen.unmount()
    })
})

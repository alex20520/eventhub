import type { GroupPaymentStatusResponse, MyRegistrationGroupResponse } from '@repo/api'

import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { PaymentResultReader } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-reader'

const groupId = '019b1000-0000-7000-8000-000000000004'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'

afterEach(() => {
    vi.useRealTimers()
})

function snapshot(confirmed = false): GroupPaymentStatusResponse {
    return {
        groupId,
        eventId: 'result-event',
        paymentVersion: 1,
        amountMinor: confirmed ? 0 : 100,
        currency: confirmed ? null : 'RUB',
        holdExpiresAt: confirmed ? null : '2099-01-01T10:00:00Z',
        offer: null,
        payment: null,
        seats: [
            {
                registrationId,
                status: confirmed ? 'confirmed' : 'pending_payment',
                effectiveStatus: confirmed ? 'confirmed' : 'pending_payment',
                amountMinor: confirmed ? 0 : 100,
                currency: confirmed ? null : 'RUB',
            },
        ],
    }
}

function groupData(): MyRegistrationGroupResponse {
    return {
        group: {
            groupId,
            eventId: 'result-event',
            isGroupAuthor: true,
            event: {
                title: 'Result event',
                url: '/events/result-event',
                startsAt: '2099-01-01T10:00:00Z',
                endsAt: null,
                timezone: 'Europe/Moscow',
                published: true,
                lastReschedule: null,
            },
            amountMinor: 0,
            currency: null,
            holdExpiresAt: null,
            seats: snapshot(true).seats.map((seat) => ({
                ...seat,
                participant: { name: 'Result participant', email: 'result@example.test' },
                holdExpiresAt: null,
                cancellation: null,
                financial: null,
                payment: null,
                refund: null,
                actions: {
                    cancel: {
                        allowed: false,
                        reason: 'cancellation_closed',
                        cutoffAt: '2099-01-01T09:45:00Z',
                        financialConsequence: null,
                    },
                    pay: null,
                },
            })),
        },
    }
}

function groupResponse() {
    return Response.json(groupData())
}

function latePaymentOutcome(restored: boolean, published: boolean, cancelled: boolean) {
    const group = groupData()
    const holdExpiresAt = '2026-01-01T10:00:00Z'
    const paymentId = '019b1000-0000-7000-8000-000000000005'
    const baseSeat = group.group.seats[0]!
    group.group.event.published = published
    group.group.holdExpiresAt = holdExpiresAt
    group.group.currency = 'RUB'
    group.group.amountMinor = restored ? 19_800 : 0
    group.group.seats = [registrationId, '019b1000-0000-7000-8000-000000000002'].map(
        (id, index) => ({
            ...baseSeat,
            registrationId: id,
            participant: { name: `Late colleague ${index}`, email: `late${index}@example.test` },
            status: restored ? 'confirmed' : 'expired',
            amountMinor: 9900,
            currency: 'RUB',
            holdExpiresAt,
            refund: restored
                ? null
                : [
                      {
                          refundId: `019b1000-0000-7000-8000-00000000001${index}`,
                          paymentId,
                          status: 'reserved',
                          reason: 'late_capture_unrestored',
                          amountMinor: 9900,
                          currency: 'RUB',
                      },
                  ],
        }),
    )

    if (cancelled) {
        group.group.seats.push({
            ...baseSeat,
            registrationId: '019b1000-0000-7000-8000-000000000007',
            participant: { name: 'Cancelled colleague', email: 'cancelled@example.test' },
            status: 'cancelled',
            amountMinor: 9900,
            currency: 'RUB',
            refund: [
                {
                    refundId: '019b1000-0000-7000-8000-000000000012',
                    paymentId,
                    status: 'reserved',
                    reason: 'cancelled_share',
                    amountMinor: 9900,
                    currency: 'RUB',
                },
            ],
        })
    }

    const status: GroupPaymentStatusResponse = {
        ...snapshot(),
        amountMinor: group.group.amountMinor,
        currency: 'RUB',
        holdExpiresAt,
        paymentVersion: cancelled ? 2 : 1,
        seats: group.group.seats.map((seat) => ({
            registrationId: seat.registrationId,
            status: seat.status,
            effectiveStatus: seat.status,
            amountMinor: seat.amountMinor,
            currency: seat.currency,
        })),
        payment: {
            paymentId,
            paymentVersion: 1,
            attemptNumber: 1,
            status: 'succeeded',
            amountMinor: cancelled ? 29_700 : 19_800,
            currency: 'RUB',
            holdExpiresAt,
            createdAt: '2026-01-01T09:45:00Z',
            capturedAt: '2026-01-01T10:05:00Z',
            accountedAt: '2026-01-01T10:06:00Z',
            signedSuccessReceivedAt: '2026-01-01T10:06:00Z',
            reviewStatus: !restored || cancelled ? 'refund_pending' : 'not_required',
            pendingRefundAmountMinor: restored ? (cancelled ? 9900 : 0) : 19_800,
            refundedAmountMinor: 0,
        },
    }

    return { group, status }
}

function reader(locale: 'en' | 'ru' = 'ru', owner = ownerUserId, client = new QueryClient()) {
    return (
        <StrictMode>
            <QueryClientProvider client={client}>
                <ParticipantSessionContext
                    value={{
                        ownerUserId: owner,
                        runProtected: async (_owner, operation) => operation(),
                    }}
                >
                    <PaymentResultReader groupId={groupId} locale={locale} />
                </ParticipantSessionContext>
            </QueryClientProvider>
        </StrictMode>
    )
}

describe.each(['ru', 'en'] as const)('Поздняя оплата группы по ответам API: %s', (locale) => {
    const labels = getMessages(locale)

    it.each([
        { published: true, cancelled: false },
        { published: false, cancelled: false },
        { published: true, cancelled: true },
        { published: false, cancelled: true },
    ])(
        'показывает всех восстановленных с исходной ценой; published=$published, добровольная отмена=$cancelled',
        async ({ cancelled, published }) => {
            const { group, status } = latePaymentOutcome(true, published, cancelled)
            const request = vi.fn<typeof fetch>(async (url) =>
                Response.json(
                    typeof url === 'string' && url.endsWith('/payment-status') ? status : group,
                ),
            )
            vi.stubGlobal('fetch', request)
            const screen = await render(reader(locale))
            const seats = page.getByRole('region', { name: labels.registration.seatStatus })
            await expect
                .poll(
                    () =>
                        seats.getByText(labels.registration.confirmed, { exact: true }).elements()
                            .length,
                )
                .toBe(2)

            for (const seat of group.group.seats) {
                const card = seats.getByRole('listitem').filter({ hasText: seat.registrationId })
                await expect
                    .element(card.getByText(seat.participant.name, { exact: true }))
                    .toBeVisible()
                await expect
                    .element(card.getByText(seat.participant.email, { exact: true }))
                    .toBeVisible()
                await expect
                    .element(card.getByText(eventPrice(seat, locale), { exact: true }))
                    .toBeVisible()
                const state =
                    seat.status === 'cancelled'
                        ? labels.registration.cancelled
                        : labels.registration.confirmed
                await expect.element(card.getByText(state, { exact: true })).toBeVisible()
            }

            for (const seat of group.group.seats.filter((seat) => seat.status === 'cancelled')) {
                const card = seats.getByRole('listitem').filter({ hasText: seat.registrationId })
                await expect
                    .element(card.getByText(labels.registration.confirmed, { exact: true }))
                    .not.toBeInTheDocument()
                await expect
                    .element(
                        card.getByText(labels.paymentResult.refundReasons.cancelled_share, {
                            exact: true,
                        }),
                    )
                    .toBeVisible()
            }

            const payment = page.getByRole('region', { name: labels.status.payment })
            await expect
                .element(payment.getByText(labels.paymentResult.paymentSucceeded, { exact: true }))
                .toBeVisible()
            await expect
                .element(payment.getByText(labels.paymentResult.paymentAccounted, { exact: true }))
                .toBeVisible()
            const pending = page.getByRole('region', {
                name: labels.paymentResult.refundPendingTotal,
            })

            expect(pending.elements()).toHaveLength(cancelled ? 1 : 0)
            expect(
                pending
                    .getByText(
                        `${eventPrice({ amountMinor: 9900, currency: 'RUB' }, locale)} · RUB`,
                        {
                            exact: true,
                        },
                    )
                    .elements(),
            ).toHaveLength(cancelled ? 1 : 0)

            await expect
                .element(seats.getByText(labels.registration.reservationExpired, { exact: true }))
                .not.toBeInTheDocument()
            await expect
                .element(page.getByRole('link', { name: labels.paymentResult.openCheckout }))
                .not.toBeInTheDocument()
            await expect.element(page.getByRole('timer')).not.toBeInTheDocument()
            expect(request).toHaveBeenCalledTimes(2)
            expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
            await screen.unmount()
        },
    )

    it('показывает отказ всей группе и возврат всех долей при нехватке мест, занятом email или лимите представителя', async () => {
        // API передаёт этим трём отказам одну причину late_capture_unrestored.
        const { group, status } = latePaymentOutcome(false, true, false)
        const request = vi.fn<typeof fetch>(async (url) =>
            Response.json(
                typeof url === 'string' && url.endsWith('/payment-status') ? status : group,
            ),
        )
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale))
        const seats = page.getByRole('region', { name: labels.registration.seatStatus })
        const pending = page.getByRole('region', { name: labels.paymentResult.refundPendingTotal })
        await expect
            .element(
                pending.getByText(`${eventPrice(status.payment!, locale)} · RUB`, { exact: true }),
            )
            .toBeVisible()

        for (const seat of group.group.seats) {
            const card = seats.getByRole('listitem').filter({ hasText: seat.registrationId })
            await expect
                .element(card.getByText(seat.participant.name, { exact: true }))
                .toBeVisible()
            await expect
                .element(card.getByText(labels.registration.reservationExpired, { exact: true }))
                .toBeVisible()
            await expect
                .element(
                    card.getByText(labels.paymentResult.refundReasons.late_capture_unrestored, {
                        exact: true,
                    }),
                )
                .toBeVisible()
            await expect
                .element(
                    card.getByText(labels.cabinet.cancellationResult.refundStatuses.reserved, {
                        exact: true,
                    }),
                )
                .toBeVisible()
            await expect
                .element(card.getByText(`${eventPrice(seat, locale)} · RUB`, { exact: true }))
                .toBeVisible()
        }

        await expect
            .element(seats.getByText(labels.registration.confirmed, { exact: true }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('region', { name: labels.paymentResult.refundCompletedTotal }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByText(labels.paymentResult.emailHint, { exact: true }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('link', { name: labels.paymentResult.openCheckout }))
            .not.toBeInTheDocument()
        const payment = page.getByRole('region', { name: labels.status.payment })
        await expect
            .element(payment.getByText(labels.paymentResult.paymentSucceeded, { exact: true }))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(2)
        expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
        await screen.unmount()
    })
})

describe('Чтение и обновление результата', () => {
    it('при возврате после минуты перечитывает результат и открывает новый цикл', async () => {
        vi.useFakeTimers({ toFake: ['Date'] })
        const request = vi.fn<typeof fetch>(async (url) =>
            Response.json(
                typeof url === 'string' && url.endsWith('/payment-status')
                    ? snapshot()
                    : groupData(),
            ),
        )
        vi.stubGlobal('fetch', request)
        focusManager.setFocused(false)

        try {
            const screen = await render(reader())
            expect(request).not.toHaveBeenCalled()
            vi.setSystemTime(Date.now() + 61_000)
            focusManager.setFocused(true)
            await expect.poll(() => request.mock.calls.length).toBe(2)
            vi.setSystemTime(Date.now() + 61_000)
            await new Promise((resolve) => {
                setTimeout(resolve, 3100)
            })
            expect(request).toHaveBeenCalledTimes(2)
            focusManager.setFocused(false)
            focusManager.setFocused(true)
            await expect.poll(() => request.mock.calls.length).toBe(4)
            await expect.poll(() => request.mock.calls.length, { timeout: 5000 }).toBe(6)
            await screen.unmount()
        } finally {
            focusManager.setFocused(undefined)
        }
    }, 15_000)

    it.each(['активная страница', 'уход со страницы', 'истечение минуты'] as const)(
        'повтор после отложенного GET: %s',
        async (scenario) => {
            vi.useFakeTimers({ toFake: ['Date'] })
            let finish!: (response: Response) => void
            const delayed = new Promise<Response>((resolve) => {
                finish = resolve
            })
            const request = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(groupResponse())
                .mockReturnValueOnce(delayed)
                .mockResolvedValueOnce(groupResponse())
                .mockResolvedValueOnce(Response.json(snapshot(true)))
            vi.stubGlobal('fetch', request)
            const client = new QueryClient()
            const screen = await render(reader('ru', ownerUserId, client))

            try {
                await expect.poll(() => request.mock.calls.length).toBe(2)
                focusManager.setFocused(false)
                focusManager.setFocused(true)
                expect(request).toHaveBeenCalledTimes(2)
                await Promise.resolve()
                const inFlight = client.getQueryCache().getAll()[0]!.promise

                if (scenario === 'уход со страницы') {
                    await screen.unmount()
                }

                if (scenario === 'истечение минуты') {
                    vi.setSystemTime(Date.now() + 60_000)
                }

                finish(Response.json(snapshot(true)))
                await inFlight

                expect(request).toHaveBeenCalledTimes(scenario === 'активная страница' ? 4 : 2)
            } finally {
                if (scenario !== 'уход со страницы') {
                    await screen.unmount()
                }

                focusManager.setFocused(undefined)
            }
        },
    )

    it('в StrictMode опрашивает только GET; сохраняет места во время обновления и после ошибки, ручной повтор получает серверный итог', async () => {
        let completeRead!: (response: Response) => void
        const delayed = new Promise<Response>((resolve) => {
            completeRead = resolve
        })
        const request = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(groupResponse())
            .mockResolvedValueOnce(Response.json(snapshot()))
            .mockResolvedValueOnce(groupResponse())
            .mockReturnValueOnce(delayed)
            .mockResolvedValueOnce(groupResponse())
            .mockResolvedValueOnce(Response.json(snapshot(true)))
        vi.stubGlobal('fetch', request)
        const labels = getMessages('ru')
        await render(reader())
        const seats = page.getByRole('region', { name: labels.registration.seatStatus })
        await expect
            .element(seats.getByText(labels.registration.pendingPayment, { exact: true }))
            .toBeVisible()
        await expect.poll(() => request.mock.calls.length, { timeout: 5000 }).toBe(4)
        await expect
            .element(page.getByText(labels.paymentResult.loading, { exact: true }))
            .toBeVisible()
        await expect.element(seats.getByText(registrationId, { exact: true })).toBeVisible()
        await expect
            .element(page.getByRole('button', { name: labels.paymentResult.refresh }))
            .toBeDisabled()
        completeRead(new Response(null, { status: 503 }))
        await expect.element(page.getByRole('alert')).toHaveTextContent(labels.paymentResult.failed)
        await expect
            .element(seats.getByText(labels.registration.pendingPayment, { exact: true }))
            .toBeVisible()
        await page.getByRole('button', { name: labels.paymentResult.refresh }).click()
        await expect
            .element(seats.getByText(labels.registration.confirmed, { exact: true }))
            .toBeVisible()
        await expect.element(page.getByRole('alert')).not.toBeInTheDocument()
        expect(request).toHaveBeenCalledTimes(6)
        await expect.element(seats.getByText('Result participant', { exact: true })).toBeVisible()

        for (const [index, [url, options]] of request.mock.calls.entries()) {
            expect(url).toBe(
                `/api/participant/registration-groups/${groupId}${index % 2 === 0 ? '?locale=ru' : '/payment-status'}`,
            )
            expect(options).toMatchObject({
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'X-Participant-Owner-Id': ownerUserId },
            })
        }
    })

    it('при отказе доступа удаляет прежние данные; чтение не возвращает их после смены владельца', async () => {
        const request = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(groupResponse())
            .mockResolvedValueOnce(Response.json(snapshot(true)))
            .mockResolvedValueOnce(groupResponse())
            .mockResolvedValueOnce(new Response(null, { status: 404 }))
            .mockResolvedValueOnce(new Response(null, { status: 404 }))
        vi.stubGlobal('fetch', request)
        const labels = getMessages('en')
        const screen = await render(reader('en'))
        await expect.element(page.getByText(registrationId, { exact: true })).toBeVisible()
        await page.getByRole('button', { name: labels.paymentResult.refresh }).click()
        await expect
            .element(page.getByText(labels.paymentResult.unavailable, { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByText(registrationId, { exact: true }))
            .not.toBeInTheDocument()
        await screen.rerender(reader('en', '019b1000-0000-7000-8000-000000000002'))
        await expect.poll(() => request.mock.calls.length).toBe(5)
        await expect
            .element(page.getByText(registrationId, { exact: true }))
            .not.toBeInTheDocument()
        expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
        await expect
            .element(page.getByText('result@example.test', { exact: true }))
            .not.toBeInTheDocument()
    })

    it('ожидает завершения защищённого чтения группы до payment-status и публикует только полный результат', async () => {
        let completeGroup!: (response: Response) => void
        const request = vi
            .fn<typeof fetch>()
            .mockImplementationOnce(
                async () =>
                    new Promise((resolve) => {
                        completeGroup = resolve
                    }),
            )
            .mockResolvedValueOnce(Response.json(snapshot(true)))
        vi.stubGlobal('fetch', request)
        const screen = await render(reader())
        await expect.poll(() => request.mock.calls.length).toBe(1)
        expect(request.mock.calls[0]?.[0]).toBe(
            `/api/participant/registration-groups/${groupId}?locale=ru`,
        )
        await expect
            .element(page.getByText('Result participant', { exact: true }))
            .not.toBeInTheDocument()
        completeGroup(groupResponse())
        await expect.element(page.getByText('Result participant', { exact: true })).toBeVisible()
        expect(request).toHaveBeenCalledTimes(2)
        await screen.unmount()
    })

    it.each([401, 404, 503])(
        'отказ первого защищённого чтения %s останавливает цепочку',
        async (status) => {
            const request = vi.fn<typeof fetch>().mockResolvedValue(new Response(null, { status }))
            vi.stubGlobal('fetch', request)
            await render(reader())
            const labels = getMessages('ru').paymentResult
            await expect
                .element(
                    page.getByText(status === 404 ? labels.unavailable : labels.failed, {
                        exact: true,
                    }),
                )
                .toBeVisible()
            expect(request).toHaveBeenCalledTimes(1)
            await expect
                .element(page.getByText('Result participant', { exact: true }))
                .not.toBeInTheDocument()
        },
    )

    it('не продолжает чтение при отсутствии права автора в проекции группы', async () => {
        const data = groupData()
        data.group.isGroupAuthor = false
        const request = vi.fn<typeof fetch>().mockResolvedValue(Response.json(data))
        vi.stubGlobal('fetch', request)
        await render(reader())
        await expect
            .element(page.getByText(getMessages('ru').paymentResult.unavailable, { exact: true }))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(1)
        await expect
            .element(page.getByText('Result participant', { exact: true }))
            .not.toBeInTheDocument()
    })

    it.each(['groupId', 'eventId', 'registrationId'] as const)(
        'не объединяет несовместимые ответы: %s',
        async (field) => {
            const data = snapshot(true)

            if (field === 'registrationId') {
                data.seats[0]!.registrationId = '019b1000-0000-7000-8000-000000000099'
            } else {
                data[field] =
                    field === 'groupId' ? '019b1000-0000-7000-8000-000000000099' : 'another-event'
            }

            const request = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(groupResponse())
                .mockResolvedValueOnce(Response.json(data))
            vi.stubGlobal('fetch', request)
            await render(reader())
            await expect
                .element(page.getByRole('alert'))
                .toHaveTextContent(getMessages('ru').paymentResult.failed)
            await expect
                .element(page.getByText('Result participant', { exact: true }))
                .not.toBeInTheDocument()
        },
    )
})

describe.each(['ru', 'en'] as const)('Истечение и последующий серверный итог: %s', (locale) => {
    it('после частичной отмены и оплаты прежней суммы читает выполняющийся и завершённый возврат, сохраняя подтверждённое и отменённое места', async () => {
        const labels = getMessages(locale)
        const group = groupData()
        const cancelledId = '019b1000-0000-7000-8000-000000000002'
        const refundId = '019b1000-0000-7000-8000-000000000006'
        const paymentId = '019b1000-0000-7000-8000-000000000005'
        group.group.seats[0]!.amountMinor = 10_000
        group.group.seats[0]!.currency = 'RUB'
        group.group.seats.push({
            ...structuredClone(group.group.seats[0]!),
            registrationId: cancelledId,
            participant: { name: 'Cancelled colleague', email: 'cancelled@example.test' },
            status: 'cancelled',
            refund: [
                {
                    refundId,
                    paymentId,
                    status: 'uncertain',
                    reason: 'cancelled_share',
                    amountMinor: 10_000,
                    currency: 'RUB',
                },
            ],
        })
        const status = snapshot(true)
        status.paymentVersion = 2
        status.currency = 'RUB'
        status.seats = group.group.seats.map((seat) => ({
            registrationId: seat.registrationId,
            status: seat.status,
            effectiveStatus: seat.status,
            amountMinor: seat.amountMinor,
            currency: seat.currency,
        }))
        status.payment = {
            paymentId,
            paymentVersion: 1,
            attemptNumber: 1,
            status: 'succeeded',
            amountMinor: 20_000,
            currency: 'RUB',
            holdExpiresAt: '2026-01-01T10:00:00Z',
            createdAt: '2026-01-01T09:45:00Z',
            capturedAt: '2026-01-01T09:50:00Z',
            accountedAt: '2026-01-01T09:51:00Z',
            signedSuccessReceivedAt: '2026-01-01T09:51:00Z',
            reviewStatus: 'refund_pending',
            pendingRefundAmountMinor: 10_000,
            refundedAmountMinor: 0,
        }
        let offline = false
        let confirmDuringRead = false
        const request = vi.fn<typeof fetch>(async (url) => {
            if (offline) {
                throw new TypeError('Failed to fetch')
            }

            if (confirmDuringRead && typeof url === 'string' && url.endsWith('/payment-status')) {
                group.group.seats[1]!.refund![0]!.status = 'succeeded'
                confirmDuringRead = false
            }
            return Response.json(
                typeof url === 'string' && url.endsWith('/payment-status') ? status : group,
            )
        })
        vi.stubGlobal('fetch', request)
        const screen = await render(reader(locale))
        const seats = page.getByRole('region', { name: labels.registration.seatStatus })
        const cancelled = seats.getByRole('listitem').filter({ hasText: cancelledId })
        const confirmed = seats.getByRole('listitem').filter({ hasText: registrationId })
        const payment = page.getByRole('region', { name: labels.status.payment })
        const pending = page.getByRole('region', { name: labels.paymentResult.refundPendingTotal })
        const completed = page.getByRole('region', {
            name: labels.paymentResult.refundCompletedTotal,
        })
        const refresh = page.getByRole('button', { name: labels.paymentResult.refresh })
        const refundPrice = `${eventPrice({ amountMinor: 10_000, currency: 'RUB' }, locale)} · RUB`
        await expect.element(pending.getByText(refundPrice, { exact: true })).toBeVisible()
        await expect.element(completed).not.toBeInTheDocument()
        await expect
            .element(cancelled.getByText(labels.registration.cancelled, { exact: true }))
            .toBeVisible()
        await expect
            .element(confirmed.getByText(labels.registration.confirmed, { exact: true }))
            .toBeVisible()
        await expect.element(cancelled.getByText(refundId, { exact: true })).toBeVisible()
        await expect
            .element(
                cancelled.getByText(labels.cabinet.cancellationResult.refundStatuses.uncertain),
            )
            .toBeVisible()
        await expect.element(cancelled.getByText(refundPrice, { exact: true })).toBeVisible()
        await expect
            .element(payment.getByText(eventPrice(status.payment, locale), { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByRole('link', { name: labels.paymentResult.openCheckout }))
            .not.toBeInTheDocument()

        confirmDuringRead = true
        status.payment.reviewStatus = 'resolved_refunded'
        status.payment.pendingRefundAmountMinor = 0
        status.payment.refundedAmountMinor = 10_000
        await refresh.click()
        await expect.element(completed.getByText(refundPrice, { exact: true })).toBeVisible()
        await expect.element(pending).not.toBeInTheDocument()
        await expect
            .element(
                cancelled.getByText(labels.cabinet.cancellationResult.refundStatuses.succeeded),
            )
            .toBeVisible()
        await expect
            .element(cancelled.getByText(labels.registration.cancelled, { exact: true }))
            .toBeVisible()
        await expect
            .element(confirmed.getByText(labels.registration.confirmed, { exact: true }))
            .toBeVisible()
        await expect
            .element(cancelled.getByText(labels.registration.confirmed, { exact: true }))
            .not.toBeInTheDocument()
        offline = true
        await refresh.click()
        await expect.element(page.getByRole('alert')).toHaveTextContent(labels.paymentResult.failed)
        await expect.element(completed.getByText(refundPrice, { exact: true })).toBeVisible()
        await expect
            .element(cancelled.getByText(labels.registration.cancelled, { exact: true }))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(7)
        expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
        await screen.unmount()
    })

    it.each(['confirmed', 'refund_pending'] as const)(
        'часы не определяют истечение, следующий GET показывает %s, потеря сети сохраняет известный итог без создания заявки',
        async (outcome) => {
            const labels = getMessages(locale)
            const boundary = Date.parse('2030-01-01T10:00:00Z')
            vi.useFakeTimers({ toFake: ['Date'], now: boundary - 1000 })
            const pending = snapshot()
            pending.holdExpiresAt = new Date(boundary).toISOString()
            const expired = structuredClone(pending)
            expired.amountMinor = 0
            expired.seats[0]!.effectiveStatus = 'expired'
            const resolved = structuredClone(expired)
            resolved.payment = {
                paymentId: '019b1000-0000-7000-8000-000000000005',
                paymentVersion: 1,
                attemptNumber: 1,
                status: 'succeeded',
                amountMinor: 100,
                currency: 'RUB',
                holdExpiresAt: pending.holdExpiresAt,
                createdAt: new Date(boundary - 60_000).toISOString(),
                capturedAt: new Date(boundary + 1000).toISOString(),
                accountedAt: new Date(boundary + 2000).toISOString(),
                signedSuccessReceivedAt: new Date(boundary + 2000).toISOString(),
                reviewStatus: outcome === 'refund_pending' ? 'refund_pending' : 'not_required',
                refundedAmountMinor: 0,
                pendingRefundAmountMinor: outcome === 'refund_pending' ? 100 : 0,
            }

            if (outcome === 'confirmed') {
                resolved.seats[0]!.status = 'confirmed'
                resolved.seats[0]!.effectiveStatus = 'confirmed'
            }

            let current = pending
            let offline: 'group' | 'status' | null = null
            let completeStatus!: (response: Response) => void
            let waitForStatus = false
            const request = vi.fn<typeof fetch>(async (url) => {
                const statusRequest = typeof url === 'string' && url.endsWith('/payment-status')

                if (offline === (statusRequest ? 'status' : 'group')) {
                    throw new TypeError('Failed to fetch')
                }

                if (url === `/api/participant/registration-groups/${groupId}?locale=${locale}`) {
                    return groupResponse()
                }

                if (url === `/api/participant/registration-groups/${groupId}/payment-status`) {
                    if (waitForStatus) {
                        return new Promise<Response>((resolve) => {
                            completeStatus = resolve
                        })
                    }

                    return Response.json(current)
                }

                throw new Error('Unexpected result request')
            })
            vi.stubGlobal('fetch', request)
            const screen = await render(reader(locale))
            const seats = page.getByRole('region', { name: labels.registration.seatStatus })
            const refresh = page.getByRole('button', { name: labels.paymentResult.refresh })
            await expect
                .element(seats.getByText(labels.registration.pendingPayment, { exact: true }))
                .toBeVisible()
            vi.setSystemTime(boundary + 1000)
            await expect
                .element(seats.getByText(labels.registration.reservationExpired, { exact: true }))
                .not.toBeInTheDocument()

            current = expired
            waitForStatus = true
            await refresh.click()
            await expect.poll(() => request.mock.calls.length).toBe(4)
            await expect
                .element(seats.getByText(labels.registration.pendingPayment, { exact: true }))
                .toBeVisible()
            completeStatus(Response.json(current))
            waitForStatus = false
            await expect
                .element(seats.getByText(labels.registration.reservationExpired, { exact: true }))
                .toBeVisible()
            await expect.element(page.getByText(labels.paymentResult.expiredHint)).toBeVisible()
            await expect
                .element(page.getByRole('link', { name: labels.paymentResult.openCheckout }))
                .not.toBeInTheDocument()

            offline = 'group'
            await refresh.click()
            await expect
                .element(page.getByRole('alert'))
                .toHaveTextContent(labels.paymentResult.failed)
            await expect
                .element(seats.getByText(labels.registration.reservationExpired, { exact: true }))
                .toBeVisible()
            await expect
                .element(page.getByText(labels.paymentResult.refundPending))
                .not.toBeInTheDocument()

            offline = null
            current = resolved
            await refresh.click()
            const resultLabel =
                outcome === 'confirmed'
                    ? labels.registration.confirmed
                    : labels.paymentResult.refundPending
            await expect.element(page.getByText(resultLabel, { exact: true })).toBeVisible()
            await expect.element(page.getByRole('alert')).not.toBeInTheDocument()

            expect(page.getByText(labels.paymentResult.expiredHint).elements()).toHaveLength(
                outcome === 'confirmed' ? 0 : 1,
            )
            expect(
                seats.getByText(labels.registration.confirmed, { exact: true }).elements(),
            ).toHaveLength(outcome === 'confirmed' ? 1 : 0)
            expect(
                seats.getByText(labels.registration.reservationExpired, { exact: true }).elements(),
            ).toHaveLength(outcome === 'confirmed' ? 0 : 1)

            offline = 'status'
            await refresh.click()
            await expect
                .element(page.getByRole('alert'))
                .toHaveTextContent(labels.paymentResult.failed)
            await expect.element(page.getByText(resultLabel, { exact: true })).toBeVisible()
            await expect.element(page.getByText(groupId, { exact: true })).toBeVisible()
            expect(request).toHaveBeenCalledTimes(9)
            await expect
                .element(page.getByText(labels.paymentResult.paymentSucceeded, { exact: true }))
                .toBeVisible()
            await expect
                .element(page.getByText(resolved.payment.paymentId, { exact: true }))
                .toBeVisible()
            expect(request.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
            await expect
                .element(page.getByText(labels.paymentResult.paymentFailed, { exact: true }))
                .not.toBeInTheDocument()
            await screen.unmount()
        },
    )
})

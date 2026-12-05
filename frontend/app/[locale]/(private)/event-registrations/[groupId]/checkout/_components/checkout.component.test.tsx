import type {
    GroupPaymentResponse,
    GroupPaymentStatusResponse,
    MyRegistrationGroupResponse,
    MyRegistrationGroupSeat,
} from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { CheckoutSnapshot } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'

import { onlineManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { assembleCheckoutSnapshot } from '#/modules/registration/checkout-snapshot'
import {
    clearPaymentOperation,
    savePaymentOperation,
} from '#/modules/registration/payment-operation'
import { nextRouterMock } from '#/tests/mocks/next-navigation'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { CabinetSessionBoundary } from '@/[locale]/(private)/cabinet/_components/cabinet-session-boundary'
import { Checkout } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'
import { CheckoutReader } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-reader'
import { useCheckoutPayment } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/use-checkout-payment'

const groupId = '019b1000-0000-7000-8000-000000000004'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const groupPath = `/api/participant/registration-groups/${groupId}`

afterEach(() => {
    clearPaymentOperation(ownerUserId, groupId)
    vi.useRealTimers()
    onlineManager.setOnline(true)
})

function seat(
    index: number,
    overrides: Partial<MyRegistrationGroupSeat> = {},
): MyRegistrationGroupSeat {
    return {
        registrationId: `019b1000-0000-7000-8000-${String(index).padStart(12, '0')}`,
        participant: { name: `Участник ${index}`, email: `colleague-${index}@example.test` },
        status: 'pending_payment',
        amountMinor: 10_000,
        currency: 'RUB',
        holdExpiresAt: '2099-12-01T10:15:00Z',
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            cancel: {
                allowed: false,
                reason: 'cancellation_closed',
                cutoffAt: '2099-12-01T10:45:00Z',
                financialConsequence: null,
            },
            pay: null,
        },
        ...overrides,
    }
}

function fixture(seats = [seat(2), seat(3)], overrides: Partial<GroupPaymentStatusResponse> = {}) {
    const group: MyRegistrationGroupResponse = {
        group: {
            groupId,
            eventId: 'checkout-event',
            isGroupAuthor: true,
            registrationMode: 'group',
            event: {
                title: 'Событие с изменившейся ценой',
                url: '/api/v1/ru/events/checkout-event',
                startsAt: '2099-12-01T11:00:00Z',
                endsAt: null,
                timezone: 'Europe/Moscow',
                published: true,
                lastReschedule: null,
            },
            seats,
            amountMinor: 20_000,
            currency: 'RUB',
            holdExpiresAt: '2099-12-01T10:15:00Z',
        },
    }
    const status: GroupPaymentStatusResponse = {
        groupId,
        eventId: 'checkout-event',
        paymentVersion: 2,
        amountMinor: 20_000,
        currency: 'RUB',
        holdExpiresAt: '2099-12-01T10:15:00Z',
        seats: seats.map((item) => ({
            registrationId: item.registrationId,
            status: item.status,
            effectiveStatus: item.status,
            amountMinor: item.amountMinor,
            currency: item.currency,
        })),
        payment: null,
        offer: null,
        ...overrides,
    }

    return { group, status }
}

function snapshotResponse(data: ReturnType<typeof fixture>) {
    return Response.json(assembleCheckoutSnapshot(groupId, data.group.group, data.status))
}

function mockReads(data: ReturnType<typeof fixture>, locale: Locale) {
    const request = vi.fn<typeof fetch>(async (input) => {
        if (input === `${groupPath}/checkout?locale=${locale}`) {
            return snapshotResponse(data)
        }
        throw new Error('Unexpected checkout request')
    })
    vi.stubGlobal('fetch', request)
    return request
}

function checkout(locale: Locale, initialData?: CheckoutSnapshot) {
    return (
        <ParticipantSessionContext value={testSession(ownerUserId)}>
            <QueryClientProvider client={new QueryClient()}>
                <TestQuerySnapshot
                    queryKey={participantKeys.checkout(ownerUserId, locale, groupId)}
                    data={initialData}
                >
                    <CheckoutReader groupId={groupId} locale={locale} />
                </TestQuerySnapshot>
            </QueryClientProvider>
        </ParticipantSessionContext>
    )
}

const deadline = '2030-01-01T12:15:00Z'
const boundary = Date.parse(deadline)
const redirectUrl = 'https://gateway.example.test/pay/current-attempt'

function allowPayment(data: ReturnType<typeof fixture>, waiting = false) {
    for (const item of data.group.group.seats) {
        item.actions.pay = {
            allowed: !waiting,
            reason: waiting ? 'awaiting_reconciliation' : null,
            groupId,
            paymentVersion: data.status.paymentVersion,
            amountMinor: data.status.amountMinor,
            currency: data.status.currency,
            holdExpiresAt: data.status.holdExpiresAt,
            paymentStatusUrl: `${groupPath}/payment-status`,
        }
    }
}

function PaymentRace({
    current,
    locale,
    readCurrent,
}: {
    current: CheckoutSnapshot
    locale: Locale
    readCurrent: () => Promise<CheckoutSnapshot>
}) {
    const payment = useCheckoutPayment(groupId, readCurrent)

    return (
        <>
            <Checkout
                snapshot={current}
                locale={locale}
                paymentBlocked={payment.operation !== null || payment.state === 'busy'}
                onDeadline={() => {}}
                onPay={() => {
                    void payment.pay()
                }}
            />
            <p data-testid="payment-state">{payment.state}</p>
        </>
    )
}

function paidFixture() {
    return fixture([seat(2, { holdExpiresAt: deadline })], {
        holdExpiresAt: deadline,
        offer: {
            paymentId: '019b1000-0000-7000-8000-000000000008',
            redirectUrl,
        },
    })
}

function cancelledFixture(paymentStatus: 'pending' | 'succeeded' = 'pending') {
    return fixture([seat(2, { status: 'cancelled' }), seat(3, { status: 'cancelled' })], {
        amountMinor: 0,
        paymentVersion: 3,
        holdExpiresAt: deadline,
        payment: {
            paymentId: '019b1000-0000-7000-8000-000000000008',
            paymentVersion: 2,
            attemptNumber: 1,
            status: paymentStatus,
            amountMinor: 20_000,
            currency: 'RUB',
            holdExpiresAt: deadline,
            createdAt: '2029-12-01T10:00:00Z',
            capturedAt: paymentStatus === 'succeeded' ? '2030-01-01T12:14:30Z' : null,
            accountedAt: null,
            signedSuccessReceivedAt: null,
            reviewStatus: 'not_required',
            refundedAmountMinor: 0,
            pendingRefundAmountMinor: 0,
        },
    })
}

function fakeClock(now: number) {
    vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
    vi.setSystemTime(now)
}

describe.each(['ru', 'en'] as const)('checkout: %s', (locale) => {
    const labels = getMessages(locale).checkout

    function total(screen: Awaited<ReturnType<typeof render>>) {
        return screen
            .getByText(getMessages(locale).registration.total, { exact: true })
            .element()
            .parentElement?.querySelector('strong')
            ?.textContent?.replaceAll(/\s/g, ' ')
    }

    function seatPrices(screen: Awaited<ReturnType<typeof render>>) {
        return [
            ...screen
                .getByRole('list', { name: labels.participants })
                .element()
                .querySelectorAll('li strong'),
        ].map((item) => item.textContent?.replaceAll(/\s/g, ' '))
    }

    function expectCancelled(screen: Awaited<ReturnType<typeof render>>) {
        expect(
            screen
                .getByRole('link', { name: getMessages(locale).registration.openApplication })
                .element()
                .getAttribute('href'),
        ).toBe(`/${locale}/cabinet/event-registrations/${groupId}`)
        expect(screen.container.textContent).not.toContain('Участник 2')
        expect(screen.container.textContent).not.toContain('Участник 3')
        expect(screen.container.textContent).not.toContain(
            getMessages(locale).status.states.placeConfirmed,
        )
        expect(screen.container.querySelector('[role="timer"]')).toBeNull()
        expect(screen.getByRole('region', { name: labels.deadline }).query()).toBeNull()
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        expect(
            [...screen.container.querySelectorAll('button')].map((item) => item.textContent),
        ).toStrictEqual([labels.retry])
        expect(screen.container.textContent).not.toContain(labels.paymentUnknown)
        expect(screen.container.textContent).not.toContain(labels.paymentWaiting)
        expect(total(screen)).toBe(locale === 'ru' ? '0 ₽' : 'RUB 0')
    }

    it('показывает серверный снимок без повторного GET до обновления', async () => {
        const data = fixture()
        const request = mockReads(data, locale)
        const initial = assembleCheckoutSnapshot(groupId, data.group.group, data.status)
        const screen = await render(checkout(locale, initial))
        await expect.element(screen.getByText('Участник 2')).toBeVisible()
        expect(request).not.toHaveBeenCalled()
        await screen.getByRole('button', { name: labels.retry }).click()
        expect(request).toHaveBeenCalledTimes(1)
    })

    it('при восстановлении страницы скрывает checkout до проверки владельца нового снимка', async () => {
        const data = fixture()
        allowPayment(data)
        const initial = assembleCheckoutSnapshot(groupId, data.group.group, data.status)
        const client = new QueryClient()
        const key = participantKeys.checkout(ownerUserId, locale, groupId)
        const currentSession = { user: { id: ownerUserId, email: 'owner@example.test' } }
        const fetchSession = vi.fn(async () => Response.json(currentSession))
        vi.stubGlobal('fetch', fetchSession)
        const view = (snapshotId: string) => (
            <CabinetSessionBoundary
                snapshotId={snapshotId}
                expectedOwnerUserId={ownerUserId}
                labels={getMessages(locale).auth}
                returnPath={`/${locale}/event-registrations/${groupId}/checkout`}
                recheckAccessOnRestore
            >
                <TestQuerySnapshot queryKey={key} data={initial}>
                    <CheckoutReader groupId={groupId} locale={locale} />
                </TestQuerySnapshot>
            </CabinetSessionBoundary>
        )
        const screen = await render(view('before'), client)
        const participant = screen.getByText('Участник 2')
        await expect.element(participant).toBeVisible()
        globalThis.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))
        expect(participant.query()).toBeNull()
        expect(client.getQueryData(key)).toBeUndefined()
        globalThis.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))
        expect(nextRouterMock.refresh).toHaveBeenCalled()
        expect(participant.query()).toBeNull()
        expect(
            screen.getByRole('button', { name: new RegExp(labels.continuePayment) }).query(),
        ).toBeNull()
        currentSession.user.id = 'other-owner'
        await screen.rerender(view('after'))
        await expect
            .element(screen.getByText(getMessages(locale).auth.sessionChanged))
            .toBeVisible()
        expect(participant.query()).toBeNull()
        expect(client.getQueryData(key)).toBeUndefined()
    })

    it('react query объединяет focus и visibility во время одного GET', async () => {
        const data = fixture()
        const request = mockReads(data, locale)
        const initial = assembleCheckoutSnapshot(groupId, data.group.group, data.status)
        const screen = await render(checkout(locale, initial))
        await expect.element(screen.getByText('Участник 2')).toBeVisible()
        globalThis.dispatchEvent(new PageTransitionEvent('pageshow'))
        expect(request).not.toHaveBeenCalled()

        const pending = Promise.withResolvers<Response>()
        request.mockReturnValue(pending.promise)
        globalThis.dispatchEvent(new Event('focus'))
        document.dispatchEvent(new Event('visibilitychange', { bubbles: true }))
        await expect.element(screen.getByRole('button', { name: labels.retry })).toBeDisabled()
        expect(request).toHaveBeenCalledTimes(1)
        pending.resolve(snapshotResponse(data))
        await expect.element(screen.getByRole('button', { name: labels.retry })).toBeEnabled()
        expect(request).toHaveBeenCalledTimes(1)

        request.mockImplementation(async () => snapshotResponse(data))
        document.dispatchEvent(new Event('visibilitychange', { bubbles: true }))
        await vi.waitFor(() => expect(request).toHaveBeenCalledTimes(2))
        await expect.element(screen.getByRole('button', { name: labels.retry })).toBeEnabled()
    })

    it('после полной отмены обновляет ту же заявку, убирает оплату и не восстанавливает места', async () => {
        fakeClock(boundary - 60_000)
        const data = fixture([seat(2), seat(3)], {
            holdExpiresAt: deadline,
            offer: { paymentId: '019b1000-0000-7000-8000-000000000008', redirectUrl },
        })
        allowPayment(data)
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()

        const cancelled = cancelledFixture()
        // Даже более раннее чтение кабинета не отменяет актуальное состояние платёжного API.
        request.mockImplementation(async () =>
            snapshotResponse({ group: data.group, status: cancelled.status }),
        )
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect.element(screen.getByText(labels.cancelled)).toBeVisible()
        expectCancelled(screen)
        await expect
            .element(
                screen.getByRole('link', {
                    name: getMessages(locale).registration.openApplication,
                }),
            )
            .toHaveAttribute('href', `/${locale}/cabinet/event-registrations/${groupId}`)

        await screen.getByRole('button', { name: labels.retry }).click()
        await expect.element(screen.getByText(labels.cancelled)).toBeVisible()
        const readsBeforeDeadline = request.mock.calls.length
        expect(readsBeforeDeadline).toBeGreaterThanOrEqual(3)
        await vi.advanceTimersByTimeAsync(120_000)
        expectCancelled(screen)
        expect(request).toHaveBeenCalledTimes(readsBeforeDeadline)
        expect(request.mock.calls.every(([, init]) => init?.method === 'GET')).toBe(true)
    })

    it('возврат на вкладку шлюза читает отменённую заявку, даже при успехе платежа', async () => {
        fakeClock(boundary - 60_000)
        const data = fixture([seat(2), seat(3)], {
            holdExpiresAt: deadline,
            offer: { paymentId: '019b1000-0000-7000-8000-000000000008', redirectUrl },
        })
        allowPayment(data)
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()

        const cancelled = cancelledFixture('succeeded')
        const pending = Promise.withResolvers<Response>()
        request.mockImplementation(async () => pending.promise)
        globalThis.dispatchEvent(new Event('visibilitychange'))
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeDisabled()
        expect(screen.getByText(labels.loading).query()).toBeNull()
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        // Соседние события возврата не запускают перекрывающиеся чтения.
        globalThis.dispatchEvent(new Event('visibilitychange'))
        pending.resolve(snapshotResponse(cancelled))
        await expect.element(screen.getByText(labels.cancelled)).toBeVisible()
        expect(screen.container.querySelector('[role="timer"]')).toBeNull()
        expect(
            screen.getByRole('button', { name: new RegExp(labels.continuePayment) }).query(),
        ).toBeNull()
        expect(request).toHaveBeenCalledTimes(2)
        expect(request.mock.calls.map(([url]) => url)).toStrictEqual([
            `${groupPath}/checkout?locale=${locale}`,
            `${groupPath}/checkout?locale=${locale}`,
        ])
        expect(request.mock.calls.every(([, init]) => init?.method === 'GET')).toBe(true)
    })

    it('после перезагрузки с сохранённой попыткой читает полную отмену без восстановления оплаты', async () => {
        fakeClock(boundary - 60_000)
        const request = mockReads(cancelledFixture(), locale)
        expect(
            savePaymentOperation({
                version: 1,
                ownerUserId,
                groupId,
                paymentVersion: 2,
                key: '019b1000-0000-7000-8000-000000000009',
            }),
        ).toBe(true)
        const first = await render(checkout(locale))
        await expect.element(first.getByText(labels.cancelled)).toBeVisible()
        expectCancelled(first)
        await first.unmount()

        const screen = await render(checkout(locale))
        await expect.element(screen.getByText(labels.cancelled)).toBeVisible()
        expectCancelled(screen)
        await vi.advanceTimersByTimeAsync(120_000)
        expect(request).toHaveBeenCalledTimes(2)

        for (const [url, init] of request.mock.calls) {
            expect(url).toBe(`${groupPath}/checkout?locale=${locale}`)
            expect(init).toMatchObject({ method: 'GET', cache: 'no-store' })
        }
    })

    it.each(['created', 'uncertain'] as const)(
        'учитывает свежий статус %s при ранее разрешённой оплате',
        async (status) => {
            fakeClock(boundary - 60_000)
            const data = fixture([seat(2)], { holdExpiresAt: deadline })
            allowPayment(data)
            data.status.payment = {
                ...cancelledFixture().status.payment!,
                status,
                paymentVersion: data.status.paymentVersion,
            }
            mockReads(data, locale)
            const screen = await render(checkout(locale))
            await expect.element(screen.getByText(labels.paymentWaiting)).toBeVisible()
            expect(
                [...screen.container.querySelectorAll('button')].map((item) => item.textContent),
            ).toStrictEqual([labels.retry])
        },
    )

    it('после отмены одного из двух мест показывает 100 и исходный срок, ждёт без ссылки до нового предложения', async () => {
        fakeClock(boundary - 60_000)
        const data = fixture([seat(2), seat(3)], {
            holdExpiresAt: deadline,
            offer: { paymentId: '019b1000-0000-7000-8000-000000000008', redirectUrl },
        })
        allowPayment(data)
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()

        const cancelled = fixture([seat(2), seat(3, { status: 'cancelled' })], {
            holdExpiresAt: deadline,
            amountMinor: 10_000,
            paymentVersion: 3,
        })
        allowPayment(cancelled, true)
        const pending = Promise.withResolvers<Response>()
        request.mockImplementation(async () => pending.promise)
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeDisabled()
        expect(screen.getByText(labels.loading).query()).toBeNull()
        expect(total(screen)).toBe(locale === 'ru' ? '200 ₽' : 'RUB 200')
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        pending.resolve(snapshotResponse(cancelled))
        await expect.element(screen.getByText(labels.paymentWaiting)).toBeVisible()
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        expect(screen.container.textContent).not.toContain('Участник 3')
        expect(screen.container.querySelector('time')?.dateTime).toBe(deadline)
        await expect.element(screen.getByRole('timer')).toHaveTextContent('01:00')
        expect(seatPrices(screen)).toStrictEqual([locale === 'ru' ? '100 ₽' : 'RUB 100'])
        expect(total(screen)).toBe(locale === 'ru' ? '100 ₽' : 'RUB 100')
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        expect(screen.container.textContent).not.toContain(labels.pay)

        const newRedirect = 'https://gateway.example.test/pay/remaining-seat'
        cancelled.status.offer = {
            paymentId: '019b1000-0000-7000-8000-000000000009',
            redirectUrl: newRedirect,
        }
        allowPayment(cancelled)
        request.mockImplementation(async () => snapshotResponse(cancelled))
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()
        expect(screen.container.textContent).not.toContain(labels.paymentWaiting)
        expect(screen.container.querySelector('time')?.dateTime).toBe(deadline)
        expect(request).toHaveBeenCalledTimes(3)
        expect(request.mock.calls.every(([, init]) => init?.method === 'GET')).toBe(true)
    })

    it('запоздавший POST прежней версии не возвращает ссылку и новая явная оплата получает отдельный ключ', async () => {
        fakeClock(boundary - 60_000)
        const old = fixture([seat(2), seat(3)], {
            holdExpiresAt: deadline,
            offer: { paymentId: '019b1000-0000-7000-8000-000000000008', redirectUrl },
        })
        let current: CheckoutSnapshot = {
            ...old.status,
            payAllowed: true,
            awaitingReconciliation: false,
            seats: old.status.seats.map((item, index) => ({
                ...item,
                participant: old.group.group.seats[index]!.participant,
            })),
        }
        const readCurrent = vi.fn(async () => current)
        const renderPayment = () => (
            <ParticipantSessionContext value={testSession(ownerUserId)}>
                <PaymentRace current={current} locale={locale} readCurrent={readCurrent} />
            </ParticipantSessionContext>
        )
        const pending = Promise.withResolvers<Response>()
        const request = vi.fn<typeof fetch>(async () => pending.promise)
        vi.stubGlobal('fetch', request)
        const screen = await render(renderPayment())
        await screen.getByRole('button', { name: new RegExp(labels.continuePayment) }).click()
        await expect.poll(() => request.mock.calls.length).toBe(1)

        current = {
            ...current,
            paymentVersion: 3,
            amountMinor: 10_000,
            payAllowed: false,
            awaitingReconciliation: true,
            offer: null,
            seats: current.seats.map((item, index) =>
                index === 1 ? { ...item, status: 'cancelled', effectiveStatus: 'cancelled' } : item,
            ),
        }
        await screen.rerender(renderPayment())
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        expect(screen.container.textContent).not.toContain('Участник 3')
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()

        const oldAttempt: GroupPaymentResponse = {
            groupId,
            paymentId: old.status.offer!.paymentId,
            paymentVersion: 2,
            currentPaymentVersion: 2,
            attemptNumber: 1,
            status: 'pending',
            amountMinor: 20_000,
            currency: 'RUB',
            holdExpiresAt: deadline,
            redirectUrl,
            createdAt: '2029-12-01T10:00:00Z',
        }
        pending.resolve(Response.json(oldAttempt, { status: 201 }))
        await expect.element(screen.getByTestId('payment-state')).toHaveTextContent('waiting')
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        expect(request).toHaveBeenCalledTimes(1)
        expect(readCurrent).toHaveBeenCalledTimes(2)

        const newRedirect = 'https://gateway.example.test/pay/remaining-seat'
        current = {
            ...current,
            payAllowed: true,
            awaitingReconciliation: false,
            offer: { paymentId: '019b1000-0000-7000-8000-000000000009', redirectUrl: newRedirect },
        }
        await screen.rerender(renderPayment())
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(1)
        request.mockResolvedValue(
            Response.json(
                {
                    ...oldAttempt,
                    paymentVersion: 3,
                    currentPaymentVersion: 3,
                    status: 'uncertain',
                    redirectUrl: null,
                    amountMinor: 10_000,
                },
                { status: 202 },
            ),
        )
        await screen.getByRole('button', { name: new RegExp(labels.continuePayment) }).click()
        await expect.element(screen.getByTestId('payment-state')).toHaveTextContent('unknown')
        const [first, second] = request.mock.calls
        expect(first![1]?.body).toBe(JSON.stringify({ paymentVersion: 2 }))
        expect(second![1]?.body).toBe(JSON.stringify({ paymentVersion: 3 }))
        expect(new Headers(first![1]?.headers).get('Idempotency-Key')).not.toBe(
            new Headers(second![1]?.headers).get('Idempotency-Key'),
        )
        expect(screen.container.querySelector('time')?.dateTime).toBe(deadline)
    })

    it('сохраняет кнопку оплаты и показывает спиннер, пока ждём ответ', async () => {
        fakeClock(boundary - 60_000)
        const data = paidFixture()
        allowPayment(data)
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))
        const pay = screen.getByRole('button', { name: new RegExp(labels.continuePayment) })
        await expect.element(pay).toBeEnabled()
        const initial = pay.element() as HTMLButtonElement
        const pending = Promise.withResolvers<Response>()
        request.mockImplementation(async (_input, init) => {
            if (init?.method === 'POST') {
                return pending.promise
            }
            return snapshotResponse(data)
        })
        initial.click()
        await expect.element(pay).toBeDisabled()
        expect(pay.element()).toBe(initial)
        expect(initial.getAttribute('aria-busy')).toBe('true')
        expect(initial.querySelector('[data-slot="spinner"]')).not.toBeNull()
        await expect
            .poll(() => request.mock.calls.some(([, init]) => init?.method === 'POST'))
            .toBe(true)
        const callsDuringPayment = request.mock.calls.length
        globalThis.dispatchEvent(new Event('visibilitychange'))
        globalThis.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))
        await vi.advanceTimersByTimeAsync(1)
        expect(request).toHaveBeenCalledTimes(callsDuringPayment)
        pending.resolve(Response.json({}, { status: 503 }))
    })

    it('в StrictMode не запускает перекрывающиеся операции общей границы сессии', async () => {
        const request = mockReads(fixture(), locale)
        let busy = false
        const protectedRead = vi.fn(async (_owner: string, operation: () => Promise<Response>) => {
            if (busy) {
                return null
            }

            busy = true

            try {
                await Promise.resolve()
                return await operation()
            } finally {
                busy = false
            }
        })
        const screen = await render(
            <StrictMode>
                <ParticipantSessionContext
                    value={{ ...testSession(ownerUserId), runProtected: protectedRead }}
                >
                    <QueryClientProvider client={new QueryClient()}>
                        <CheckoutReader groupId={groupId} locale={locale} />
                    </QueryClientProvider>
                </ParticipantSessionContext>
            </StrictMode>,
        )
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(1)
        expect(protectedRead).toHaveBeenCalledTimes(1)
        expect(screen.container.querySelector('[role="alert"]')).toBeNull()
    })

    it('читает снимок текущей заявки, не запрашивает новую цену события и исключает отменённое место', async () => {
        const data = fixture([
            seat(2),
            seat(3, { amountMinor: 12_500 }),
            seat(5, { status: 'cancelled' }),
        ])
        data.group.group.seats.reverse()
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 3' }))
            .toBeVisible()
        const participants = screen.getByRole('list', { name: labels.participants }).element()
        expect(participants.children).toHaveLength(2)
        expect(participants.children[0]?.textContent?.replaceAll(/\s/g, ' ')).toBe(
            locale === 'ru' ? 'Участник 2100 ₽' : 'Участник 2RUB 100',
        )
        expect(participants.children[1]?.textContent?.replaceAll(/\s/g, ' ')).toBe(
            locale === 'ru' ? 'Участник 3125 ₽' : 'Участник 3RUB 125',
        )
        await expect
            .element(
                screen.getByText(getMessages(locale).registration.pendingPayment, { exact: true }),
            )
            .toBeVisible()
        expect(screen.container.textContent).not.toContain('Участник 5')
        expect(total(screen)).toBe(locale === 'ru' ? '200 ₽' : 'RUB 200')
        expect(request).toHaveBeenCalledTimes(1)

        for (const [, init] of request.mock.calls) {
            expect(init).toMatchObject({
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'x-participant-owner-id': ownerUserId },
            })
        }
    })

    it('отображает точные строки больше MAX_SAFE_INTEGER и берёт итог из payment-status', async () => {
        const data = fixture(
            [
                seat(2, { amountMinor: '9007199254740993', currency: 'USD' }),
                seat(3, { amountMinor: '9007199254740993', currency: 'USD' }),
            ],
            { amountMinor: '18014398509481987', currency: 'USD' },
        )
        mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        const price = locale === 'ru' ? '90 071 992 547 409,93 $' : '$90,071,992,547,409.93'
        expect(seatPrices(screen)).toStrictEqual([price, price])
        expect(total(screen)).toBe(
            locale === 'ru' ? '180 143 985 094 819,87 $' : '$180,143,985,094,819.87',
        )
    })

    it('показывает email участника вместо пустого имени', async () => {
        const request = mockReads(
            fixture([seat(2, { participant: { name: '', email: 'colleague-2@example.test' } })]),
            locale,
        )
        const screen = await render(checkout(locale))
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'colleague-2@example.test' }))
            .toBeVisible()
        expect(seatPrices(screen)).toStrictEqual([locale === 'ru' ? '100 ₽' : 'RUB 100'])
        expect(request).toHaveBeenCalledTimes(1)
    })

    it('не пересчитывает нулевую сумму истёкшей брони из информационных цен мест', async () => {
        const data = fixture([seat(2, { status: 'expired' })], { amountMinor: 0 })
        mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect
            .element(
                screen
                    .getByRole('listitem')
                    .filter({ hasText: getMessages(locale).status.states.bookingExpired }),
            )
            .toBeVisible()
        expect(seatPrices(screen)).toStrictEqual([locale === 'ru' ? '100 ₽' : 'RUB 100'])
        expect(total(screen)).toBe(locale === 'ru' ? '0 ₽' : 'RUB 0')
        expect(screen.container.textContent).not.toContain(getMessages(locale).booking.free)
    })

    it('читает бесплатную заявку с null валютой без таймера и действий оплаты', async () => {
        const data = fixture(
            [seat(2, { status: 'confirmed', amountMinor: 0, currency: null, holdExpiresAt: null })],
            { amountMinor: 0, currency: null, holdExpiresAt: null },
        )
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        expect(screen.container.textContent).toContain(getMessages(locale).booking.free)
        expect(screen.container.textContent).not.toContain(labels.currency)
        expect(screen.container.querySelector('[role="timer"]')).toBeNull()
        expect(screen.getByRole('region', { name: labels.deadline }).query()).toBeNull()
        expect(
            [...screen.container.querySelectorAll('button')].map((item) => item.textContent),
        ).toStrictEqual([labels.retry])
        expect(request).toHaveBeenCalledTimes(1)
    })

    it('не раскрывает частичный ответ при недоступности одного из защищённых ресурсов', async () => {
        const data = fixture()
        const request = mockReads(data, locale)
        request.mockImplementation(async () =>
            Response.json({ error: { code: 'registration_group_not_found' } }, { status: 404 }),
        )
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.unavailable)
        expect(screen.container.textContent).not.toContain('Участник 2')
        expect(screen.container.textContent).not.toContain('colleague-2@example.test')
    })

    it('отклоняет ответ другой группы и позволяет повторить только чтение', async () => {
        const data = fixture()
        data.status.groupId = '019b1000-0000-7000-8000-000000000009'
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
        expect(screen.container.textContent).not.toContain('Участник 2')
        data.status.groupId = groupId
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(2)
    })

    it('показывает ошибку при старте offline и повторяет чтение вручную после online', async () => {
        onlineManager.setOnline(false)
        const request = mockReads(fixture(), locale)
        request.mockRejectedValueOnce(new TypeError('Failed to fetch'))
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
        await expect.element(screen.getByRole('button', { name: labels.retry })).toBeVisible()
        expect(request).toHaveBeenCalledTimes(1)
        onlineManager.setOnline(true)
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        expect(screen.container.querySelector('[role="alert"]')).toBeNull()
        expect(request).toHaveBeenCalledTimes(2)
    })

    it('сохраняет состав и сумму на узком экране', async () => {
        await page.viewport(320, 900)
        const data = fixture([
            seat(2, {
                participant: {
                    name: 'ОченьДлинноеИмя'.repeat(12),
                    email: `${'long'.repeat(35)}@example.test`,
                },
            }),
        ])
        mockReads(data, locale)
        const screen = await render(<main className="eventhub-container">{checkout(locale)}</main>)

        await expect
            .element(screen.getByText(getMessages(locale).registration.total, { exact: true }))
            .toBeVisible()
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(globalThis.innerWidth)
    })

    it('ровно на сроке убирает прежнюю ссылку, читает сервер и принимает только его подтверждение', async () => {
        fakeClock(boundary - 1000)
        const data = paidFixture()
        allowPayment(data)
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('timer')).toHaveTextContent('00:01')
        expect(screen.container.querySelector('time')?.dateTime).toBe(deadline)
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()
        const pending = Promise.withResolvers<Response>()
        request.mockImplementation(async () => pending.promise)

        await vi.advanceTimersByTimeAsync(boundary - Date.now() - 1)
        expect(request).toHaveBeenCalledTimes(1)
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .toBeVisible()
        await vi.advanceTimersByTimeAsync(1)
        expect(request).toHaveBeenCalledTimes(2)
        await expect
            .element(screen.getByRole('button', { name: new RegExp(labels.continuePayment) }))
            .not.toBeInTheDocument()
        expect(screen.container.textContent).not.toContain(
            getMessages(locale).status.states.placeConfirmed,
        )
        expect(screen.container.textContent).not.toContain(
            getMessages(locale).status.states.bookingExpired,
        )
        expect(screen.container.textContent).not.toContain(
            getMessages(locale).status.states.paymentRefunded,
        )

        for (const [, init] of request.mock.calls) {
            expect(init).toMatchObject({ method: 'GET', cache: 'no-store' })
        }

        pending.resolve(
            snapshotResponse({
                ...data,
                status: {
                    ...data.status,
                    offer: null,
                    seats: data.status.seats.map((item) => ({
                        ...item,
                        status: 'confirmed',
                        effectiveStatus: 'confirmed',
                    })),
                },
            }),
        )
        await expect
            .element(
                screen
                    .getByRole('listitem')
                    .filter({ hasText: getMessages(locale).status.states.placeConfirmed }),
            )
            .toBeVisible()
        await vi.advanceTimersByTimeAsync(60_000)
        expect(request).toHaveBeenCalledTimes(2)
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
    })

    it.each([0, 1000])(
        'при открытии на границе +%i читает один раз без цикла и старой ссылки',
        async (offset) => {
            fakeClock(boundary + offset)
            const data = paidFixture()
            const request = mockReads(data, locale)
            const screen = await render(checkout(locale))

            await expect.element(screen.getByRole('timer')).toHaveTextContent('00:00')
            await expect.element(screen.getByText(labels.deadlineReached)).toBeVisible()
            expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
            await vi.advanceTimersByTimeAsync(60_000)
            expect(request).toHaveBeenCalledTimes(2)
            expect(screen.container.textContent).not.toContain(
                getMessages(locale).status.states.bookingExpired,
            )
        },
    )

    it('перезагрузка считает остаток до того же срока, не начинает новые пятнадцать минут', async () => {
        fakeClock(boundary - 60_000)
        const request = mockReads(paidFixture(), locale)
        const first = await render(checkout(locale))
        await expect.element(first.getByRole('timer')).toHaveTextContent('01:00')
        await first.unmount()
        vi.setSystemTime(boundary - 20_000)
        const second = await render(checkout(locale))
        await expect.element(second.getByRole('timer')).toHaveTextContent('00:20')
        expect(second.container.querySelector('time')?.dateTime).toBe(deadline)
        expect(request).toHaveBeenCalledTimes(2)
    })

    it('null не ставит таймер, не создаёт платёж и не перечитывает через пятнадцать минут', async () => {
        fakeClock(boundary - 60_000)
        const request = mockReads(
            fixture(
                [
                    seat(2, {
                        status: 'confirmed',
                        amountMinor: 0,
                        currency: null,
                        holdExpiresAt: null,
                    }),
                ],
                { amountMinor: 0, currency: null, holdExpiresAt: null },
            ),
            locale,
        )
        const screen = await render(checkout(locale))
        await expect
            .element(screen.getByRole('listitem').filter({ hasText: 'Участник 2' }))
            .toBeVisible()
        await vi.advanceTimersByTimeAsync(16 * 60_000)
        expect(request).toHaveBeenCalledTimes(1)
        expect(screen.container.querySelector('[role="timer"]')).toBeNull()
        expect(screen.getByRole('region', { name: labels.deadline }).query()).toBeNull()
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        expect(vi.getTimerCount()).toBe(0)
    })

    it('сбой чтения на нуле не означает финансовый отказ и допускает ручное обновление', async () => {
        fakeClock(boundary - 1000)
        const data = paidFixture()
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))
        await expect.element(screen.getByRole('timer')).toHaveTextContent('00:01')
        request.mockRejectedValue(new TypeError('Failed to fetch'))
        await vi.advanceTimersByTimeAsync(1000)
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        expect(screen.container.textContent).not.toContain(
            getMessages(locale).status.states.bookingExpired,
        )
        await vi.advanceTimersByTimeAsync(60_000)
        expect(request).toHaveBeenCalledTimes(2)
        request.mockImplementation(async () =>
            snapshotResponse({
                ...data,
                status: {
                    ...data.status,
                    amountMinor: 0,
                    offer: null,
                    seats: data.status.seats.map((item) => ({
                        ...item,
                        effectiveStatus: 'expired',
                    })),
                },
            }),
        )
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect
            .element(
                screen
                    .getByRole('listitem')
                    .filter({ hasText: getMessages(locale).status.states.bookingExpired }),
            )
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(3)
    })

    it('уход со страницы отменяет таймер, а дальний срок не переполняет таймер браузера', async () => {
        fakeClock(boundary)
        const request = mockReads(fixture(), locale)
        const screen = await render(checkout(locale))
        await expect.element(screen.getByRole('timer')).toBeVisible()
        await vi.advanceTimersByTimeAsync(2000)
        expect(request).toHaveBeenCalledTimes(1)
        await screen.unmount()
        await vi.advanceTimersByTimeAsync(24 * 60 * 60_000)
        expect(request).toHaveBeenCalledTimes(1)
    })

    it('после пропуска срока в скрытой вкладке сверяется с абсолютным временем', async () => {
        fakeClock(boundary - 60_000)
        const request = mockReads(paidFixture(), locale)
        const screen = await render(checkout(locale))
        await expect.element(screen.getByRole('timer')).toHaveTextContent('01:00')
        vi.setSystemTime(boundary + 1000)
        globalThis.dispatchEvent(new Event('focus'))
        await expect.element(screen.getByRole('timer')).toHaveTextContent('00:00')
        expect(screen.container.querySelector(`a[href="${redirectUrl}"]`)).toBeNull()
        expect(request).toHaveBeenCalledTimes(2)
    })
})

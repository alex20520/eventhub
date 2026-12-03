import type { GroupPaymentStatusResponse, MyRegistrationGroupResponse } from '@repo/api'

import { focusManager, QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { StrictMode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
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

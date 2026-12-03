import type {
    GroupPaymentStatusResponse,
    MyRegistrationGroupResponse,
    MyRegistrationGroupSeat,
} from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { onlineManager } from '@tanstack/react-query'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { CheckoutReader } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout-reader'

const groupId = '019b1000-0000-7000-8000-000000000004'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const groupPath = `/api/participant/registration-groups/${groupId}`

afterEach(() => {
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

function mockReads(data: ReturnType<typeof fixture>, locale: Locale) {
    const request = vi.fn<typeof fetch>(async (input) => {
        if (input === `${groupPath}?locale=${locale}`) {
            return Response.json(data.group)
        }

        if (input === `${groupPath}/payment-status`) {
            return Response.json(data.status)
        }

        if (typeof input === 'string' && input.includes('/events/')) {
            return Response.json({ price: { amountMinor: 15_000, currency: 'RUB' } })
        }
        throw new Error('Unexpected checkout request')
    })
    vi.stubGlobal('fetch', request)
    return request
}

function checkout(locale: Locale) {
    return (
        <ParticipantSessionContext
            value={{ ownerUserId, runProtected: async (_owner, operation) => operation() }}
        >
            <CheckoutReader groupId={groupId} locale={locale} />
        </ParticipantSessionContext>
    )
}

describe.each(['ru', 'en'] as const)('checkout: %s', (locale) => {
    const labels = getMessages(locale).checkout

    it('читает снимок текущей заявки, не запрашивает новую цену события и исключает отменённое место', async () => {
        const data = fixture([seat(2), seat(3), seat(5, { status: 'cancelled' })])
        data.group.group.seats.reverse()
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('heading', { name: 'Участник 2' })).toBeVisible()
        await expect.element(screen.getByRole('heading', { name: 'Участник 3' })).toBeVisible()
        await expect.element(screen.getByText('colleague-2@example.test')).toBeVisible()
        expect(screen.container.textContent).not.toContain('Участник 5')
        const prices = [...screen.container.querySelectorAll('dd')].map((item) =>
            item.textContent?.replaceAll(/\s/g, ' '),
        )
        expect(prices).toStrictEqual(
            locale === 'ru'
                ? ['100 ₽', 'Ожидает оплаты', '100 ₽', 'Ожидает оплаты', '200 ₽', 'RUB']
                : ['RUB 100', 'Awaiting payment', 'RUB 100', 'Awaiting payment', 'RUB 200', 'RUB'],
        )
        expect(request).toHaveBeenCalledTimes(2)

        for (const [, init] of request.mock.calls) {
            expect(init).toMatchObject({
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'X-Participant-Owner-Id': ownerUserId },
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

        await expect.element(screen.getByRole('heading', { name: 'Участник 2' })).toBeVisible()
        const prices = [...screen.container.querySelectorAll('dd')].map((item) =>
            item.textContent?.replaceAll(/\s/g, ' '),
        )
        expect(prices[0]).toBe(
            locale === 'ru' ? '90 071 992 547 409,93 $' : '$90,071,992,547,409.93',
        )
        expect(prices[4]).toBe(
            locale === 'ru' ? '180 143 985 094 819,87 $' : '$180,143,985,094,819.87',
        )
        expect(prices[5]).toBe('USD')
    })

    it('не пересчитывает нулевую сумму истёкшей брони из информационных цен мест', async () => {
        const data = fixture([seat(2, { status: 'expired' })], { amountMinor: 0 })
        mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect
            .element(screen.getByText(getMessages(locale).registration.reservationExpired))
            .toBeVisible()
        const prices = [...screen.container.querySelectorAll('dd')].map((item) =>
            item.textContent?.replaceAll(/\s/g, ' '),
        )
        expect(prices[2]).toBe(locale === 'ru' ? '0 ₽' : 'RUB 0')
        expect(prices).not.toContain(getMessages(locale).booking.free)
    })

    it('читает бесплатную заявку с null валютой без таймера и действий оплаты', async () => {
        const data = fixture(
            [seat(2, { status: 'confirmed', amountMinor: 0, currency: null, holdExpiresAt: null })],
            { amountMinor: 0, currency: null, holdExpiresAt: null },
        )
        const request = mockReads(data, locale)
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('heading', { name: 'Участник 2' })).toBeVisible()
        expect(screen.container.textContent).toContain(getMessages(locale).booking.free)
        expect(screen.container.textContent).not.toContain(labels.currency)
        expect(screen.container.querySelector('time')).toBeNull()
        expect(request).toHaveBeenCalledTimes(2)
    })

    it('не раскрывает частичный ответ при недоступности одного из защищённых ресурсов', async () => {
        const data = fixture()
        const request = mockReads(data, locale)
        request.mockImplementation(async (input) =>
            input === `${groupPath}/payment-status`
                ? Response.json(
                      { error: { code: 'registration_group_not_found' } },
                      { status: 404 },
                  )
                : Response.json(data.group),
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
        await expect.element(screen.getByRole('heading', { name: 'Участник 2' })).toBeVisible()
        expect(request).toHaveBeenCalledTimes(4)
    })

    it('показывает ошибку при старте offline и повторяет чтение вручную после online', async () => {
        onlineManager.setOnline(false)
        const request = mockReads(fixture(), locale)
        request
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
        const screen = await render(checkout(locale))

        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
        await expect.element(screen.getByRole('button', { name: labels.retry })).toBeVisible()
        expect(request).toHaveBeenCalledTimes(2)
        onlineManager.setOnline(true)
        await screen.getByRole('button', { name: labels.retry }).click()
        await expect.element(screen.getByRole('heading', { name: 'Участник 2' })).toBeVisible()
        expect(screen.container.querySelector('[role="alert"]')).toBeNull()
        expect(request).toHaveBeenCalledTimes(4)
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

        await expect.element(screen.getByText(labels.total)).toBeVisible()
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(globalThis.innerWidth)
    })
})

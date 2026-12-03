import type { GroupPaymentStatusPayment } from '@repo/api'

import type { PaymentResultSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-read'

import { zGroupPaymentStatusResponse } from '@repo/api/schemas'
import { afterEach, describe, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { PaymentResult } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result'

const groupId = '019b1000-0000-7000-8000-000000000004'
const paymentId = '019b1000-0000-7000-8000-000000000005'

function snapshot(paid = false): PaymentResultSnapshot {
    const participants = [
        { name: 'Коллега Альфа', email: 'alpha@example.test' },
        { name: 'Коллега Бета', email: 'beta@example.test' },
    ]
    const status = zGroupPaymentStatusResponse.parse({
        groupId,
        eventId: 'result-event',
        paymentVersion: 1,
        amountMinor: paid ? '18014398509481986' : 0,
        currency: paid ? 'RUB' : null,
        holdExpiresAt: paid ? '2026-01-01T10:00:00Z' : null,
        offer: null,
        payment: paid
            ? {
                  paymentId,
                  paymentVersion: 1,
                  attemptNumber: 1,
                  status: 'succeeded',
                  amountMinor: '18014398509481986',
                  currency: 'RUB',
                  holdExpiresAt: '2026-01-01T10:00:00Z',
                  createdAt: '2026-01-01T09:45:00Z',
                  capturedAt: '2026-01-01T09:50:00Z',
                  accountedAt: '2026-01-01T09:51:00Z',
                  signedSuccessReceivedAt: '2026-01-01T09:51:00Z',
                  reviewStatus: 'not_required',
                  refundedAmountMinor: 0,
                  pendingRefundAmountMinor: 0,
              }
            : null,
        seats: participants.map((_, index) => ({
            registrationId: `019b1000-0000-7000-8000-00000000000${index + 2}`,
            status: 'confirmed',
            effectiveStatus: 'confirmed',
            amountMinor: paid ? '9007199254740993' : 0,
            currency: paid ? 'RUB' : null,
        })),
    })

    return {
        ...status,
        seats: status.seats.map((seat, index) => ({ ...seat, participant: participants[index]! })),
    }
}

afterEach(() => {
    document.documentElement.removeAttribute('data-theme')
})

describe.each(['ru', 'en'] as const)('Подтверждённый результат: %s', (locale) => {
    const labels = getMessages(locale)

    it('сразу показывает бесплатные именные места без оплаты и таймера; письмо не объявляется доставленным', async () => {
        const data = snapshot()
        const screen = await render(<PaymentResult snapshot={data} locale={locale} />)
        const seats = page.getByRole('region', { name: labels.registration.seatStatus })

        for (const seat of data.seats) {
            await expect
                .element(seats.getByText(seat.participant.name, { exact: true }))
                .toBeVisible()
            await expect
                .element(seats.getByText(seat.participant.email, { exact: true }))
                .toBeVisible()
            await expect
                .element(seats.getByText(seat.registrationId, { exact: true }))
                .toBeVisible()
        }

        expect(
            seats.getByText(labels.registration.confirmed, { exact: true }).elements(),
        ).toHaveLength(2)
        const payment = page.getByRole('region', { name: labels.status.payment })
        await expect
            .element(payment.getByText(labels.cabinet.place.paymentNotRequired, { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByRole('link', { name: labels.paymentResult.openCheckout }))
            .not.toBeInTheDocument()
        await expect.element(page.getByRole('timer')).not.toBeInTheDocument()
        await expect
            .element(page.getByText(labels.paymentResult.emailHint, { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByText(labels.status.details.freeText, { exact: true }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('link', { name: labels.registration.openApplication }))
            .toHaveAttribute('href', `/${locale}/cabinet/registration-groups/${groupId}`)
        await screen.rerender(<PaymentResult snapshot={data} locale={locale} />)
        expect(
            seats.getByText(labels.registration.confirmed, { exact: true }).elements(),
        ).toHaveLength(2)
    })

    it('показывает оплаченные места, реальный ID попытки и точную сумму отдельно от мест', async () => {
        const data = snapshot(true)
        await render(<PaymentResult snapshot={data} locale={locale} />)
        const seats = page.getByRole('region', { name: labels.registration.seatStatus })
        expect(
            seats.getByText(labels.registration.confirmed, { exact: true }).elements(),
        ).toHaveLength(2)
        const payment = page.getByRole('region', { name: labels.status.payment })
        await expect.element(payment.getByText(paymentId, { exact: true })).toBeVisible()
        await expect
            .element(payment.getByText(labels.paymentResult.paymentSucceeded, { exact: true }))
            .toBeVisible()
        await expect
            .element(payment.getByText(labels.paymentResult.paymentAccounted, { exact: true }))
            .toBeVisible()
        await expect
            .element(payment.getByText(eventPrice(data.payment!, locale), { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByRole('link', { name: labels.paymentResult.openCheckout }))
            .not.toBeInTheDocument()
    })

    it('успех платежа без применения не подтверждает ожидающие места', async () => {
        const data = snapshot(true)
        data.payment!.accountedAt = null
        data.seats = data.seats.map((seat) => ({
            ...seat,
            status: 'pending_payment',
            effectiveStatus: 'pending_payment',
        }))
        await render(<PaymentResult snapshot={data} locale={locale} />)
        const seats = page.getByRole('region', { name: labels.registration.seatStatus })
        expect(
            seats.getByText(labels.registration.pendingPayment, { exact: true }).elements(),
        ).toHaveLength(2)
        await expect
            .element(seats.getByText(labels.registration.confirmed, { exact: true }))
            .not.toBeInTheDocument()
        const payment = page.getByRole('region', { name: labels.status.payment })
        await expect
            .element(payment.getByText(labels.paymentResult.paymentSucceeded, { exact: true }))
            .toBeVisible()
        await expect
            .element(payment.getByText(labels.paymentResult.paymentApplying, { exact: true }))
            .toBeVisible()
        await expect
            .element(page.getByText(labels.paymentResult.emailHint, { exact: true }))
            .not.toBeInTheDocument()
    })

    it('принятый подписанный успех не предлагает ждать оплаты, пока факт попытки ещё pending', async () => {
        const data = snapshot(true)
        data.payment!.status = 'pending'
        data.payment!.accountedAt = null
        data.seats = data.seats.map((seat) => ({
            ...seat,
            status: 'pending_payment',
            effectiveStatus: 'pending_payment',
        }))
        await render(<PaymentResult snapshot={data} locale={locale} />)
        const payment = page.getByRole('region', { name: labels.status.payment })
        await expect
            .element(payment.getByText(labels.paymentResult.paymentApplying, { exact: true }))
            .toBeVisible()
        await expect
            .element(payment.getByText(labels.paymentResult.paymentPending, { exact: true }))
            .not.toBeInTheDocument()
    })

    it('нулевая оплачиваемая сумма платной группы без попытки не выдаётся за бесплатную запись', async () => {
        const data = snapshot(true)
        data.amountMinor = 0
        data.payment = null
        data.seats = data.seats.map((seat) => ({
            ...seat,
            status: 'pending_payment',
            effectiveStatus: 'expired',
        }))
        await render(<PaymentResult snapshot={data} locale={locale} />)
        const payment = page.getByRole('region', { name: labels.status.payment })
        await expect
            .element(payment.getByText(labels.paymentResult.paymentMissing, { exact: true }))
            .toBeVisible()
        await expect
            .element(payment.getByText(labels.cabinet.place.paymentNotRequired, { exact: true }))
            .not.toBeInTheDocument()
    })

    it.each(['review', 'amount'] as const)(
        'показывает начатый сервером возврат по %s отдельно от истёкших мест и успешного списания',
        async (source) => {
            const data = snapshot(true)
            data.amountMinor = 0
            data.seats = data.seats.map((seat) => ({
                ...seat,
                status: 'pending_payment',
                effectiveStatus: 'expired',
            }))
            data.payment!.reviewStatus = source === 'review' ? 'refund_pending' : 'not_required'
            data.payment!.pendingRefundAmountMinor =
                source === 'amount' ? data.payment!.amountMinor : 0
            await render(<PaymentResult snapshot={data} locale={locale} />)
            const payment = page.getByRole('region', { name: labels.status.payment })
            await expect
                .element(payment.getByText(labels.paymentResult.refundPending, { exact: true }))
                .toBeVisible()
            await expect
                .element(payment.getByText(labels.paymentResult.paymentSucceeded, { exact: true }))
                .toBeVisible()
            expect(
                page.getByText(labels.registration.reservationExpired, { exact: true }).elements(),
            ).toHaveLength(2)
            await expect.element(page.getByText(labels.paymentResult.expiredHint)).toBeVisible()
            await expect
                .element(page.getByText(labels.registration.confirmed, { exact: true }))
                .not.toBeInTheDocument()
        },
    )

    it.each(['created', 'uncertain', 'pending', 'failed', 'expired'] as const)(
        'факт попытки %s не меняет серверное состояние места',
        async (status) => {
            const data = snapshot(true)
            data.payment = {
                ...data.payment!,
                status,
                accountedAt: null,
                capturedAt: null,
                signedSuccessReceivedAt: null,
            } satisfies GroupPaymentStatusPayment
            data.seats = data.seats.map((seat) => ({
                ...seat,
                status: 'pending_payment',
                effectiveStatus: 'pending_payment',
            }))
            await render(<PaymentResult snapshot={data} locale={locale} />)
            const states = {
                created: labels.paymentResult.paymentCreated,
                uncertain: labels.paymentResult.paymentUncertain,
                pending: labels.paymentResult.paymentPending,
                failed: labels.paymentResult.paymentFailed,
                expired: labels.paymentResult.paymentExpired,
            }
            await expect
                .element(
                    page
                        .getByRole('region', { name: labels.status.payment })
                        .getByText(states[status], { exact: true }),
                )
                .toBeVisible()
            expect(
                page
                    .getByRole('region', { name: labels.registration.seatStatus })
                    .getByText(labels.registration.pendingPayment, { exact: true })
                    .elements(),
            ).toHaveLength(2)
        },
    )

    it.each(['light', 'dark'])(
        'переносит длинные данные и сохраняет доступный с клавиатуры переход в кабинет: %s',
        async (theme) => {
            document.documentElement.dataset.theme = theme
            const data = snapshot()
            data.seats[0]!.participant.name = 'ДлинноеИмяУчастника'.repeat(10)
            const screen = await render(
                <div style={{ width: 288 }}>
                    <PaymentResult snapshot={data} locale={locale} />
                </div>,
            )
            expect(screen.container.firstElementChild!.scrollWidth).toBeLessThanOrEqual(288)
            const link = page.getByRole('link', { name: labels.registration.openApplication })
            link.element().focus()
            await expect.element(link).toHaveFocus()
            expect(link.element().getBoundingClientRect().height).toBeGreaterThanOrEqual(44)
        },
    )
})

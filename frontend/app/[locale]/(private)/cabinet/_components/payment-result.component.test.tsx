import type { CancellationRefund } from '@repo/api'

import { afterEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { Checkout } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'
import {
    groupData,
    payment,
    paymentId,
} from '@/[locale]/(private)/cabinet/_components/payment-result-test-data'

afterEach(() => {
    vi.useRealTimers()
    document.documentElement.removeAttribute('data-theme')
})

describe.each(['ru', 'en'] as const)('Результат в канонических деталях заявки: %s', (locale) => {
    const labels = getMessages(locale)
    const { states } = labels.status

    it.each([
        ['до начала', '2030-01-01T09:59:59Z', 'confirmed'],
        ['ровно в начало', '2030-01-01T10:00:00Z', 'refund_pending'],
        ['после начала', '2030-01-01T10:00:01Z', 'refund_pending'],
    ] as const)(
        'после локального нуля показывает серверный итог задержанного webhook: %s',
        async (_boundary, capturedAt, outcome) => {
            const holdExpiresAt = '2030-01-01T09:59:30Z'
            vi.useFakeTimers({ toFake: ['Date'], now: Date.parse(holdExpiresAt) - 1000 })
            const { group } = groupData(true)
            const onDeadline = vi.fn()
            const onPay = vi.fn()
            const screen = await render(
                <Checkout
                    locale={locale}
                    paymentBlocked={false}
                    snapshot={{
                        ...group,
                        paymentVersion: 1,
                        holdExpiresAt,
                        seats: group.seats.map((seat) => ({
                            ...seat,
                            status: 'pending_payment',
                            effectiveStatus: 'pending_payment',
                        })),
                        payment: null,
                        offer: null,
                        payAllowed: true,
                        awaitingReconciliation: false,
                    }}
                    onDeadline={onDeadline}
                    onPay={onPay}
                />,
            )
            const payName = `${labels.cabinet.list.pay} · ${eventPrice(group, locale)}`
            await expect.element(page.getByRole('timer')).toHaveTextContent('00:01')
            await expect
                .element(page.getByRole('button', { name: payName, exact: true }))
                .toBeVisible()
            vi.setSystemTime(Date.parse(holdExpiresAt))
            globalThis.dispatchEvent(new Event('focus'))
            await expect.element(page.getByRole('timer')).toHaveTextContent('00:00')
            expect(onDeadline).toHaveBeenCalledTimes(1)
            expect(onPay).not.toHaveBeenCalled()
            await expect
                .element(page.getByRole('button', { name: payName, exact: true }))
                .not.toBeInTheDocument()

            group.amountMinor = 0

            for (const seat of group.seats) {
                seat.status = 'expired'
                seat.payment = null
            }

            await screen.rerender(<CabinetGroup group={group} locale={locale} />)
            expect(page.getByText(states.bookingExpired, { exact: true }).elements()).toHaveLength(
                2,
            )
            vi.setSystemTime(Date.parse('2030-01-01T10:02:00Z'))
            expect(Date.now()).toBeGreaterThan(Date.parse(group.event.startsAt))

            for (const [index, seat] of group.seats.entries()) {
                seat.status = outcome === 'confirmed' ? 'confirmed' : 'expired'
                seat.payment = [payment({ capturedAt })]

                if (outcome === 'refund_pending') {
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
                        payments: seat.payment,
                        refunds: seat.refund,
                    }
                }
            }

            await screen.rerender(<CabinetGroup group={group} locale={locale} />)
            expect(page.getByText(states.placeConfirmed, { exact: true }).elements()).toHaveLength(
                outcome === 'confirmed' ? 2 : 0,
            )
            expect(page.getByText(states.bookingExpired, { exact: true }).elements()).toHaveLength(
                outcome === 'confirmed' ? 0 : 2,
            )

            const finances = page.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
            expect(
                finances.getByText(states.paymentRefundPending, { exact: true }).elements(),
            ).toHaveLength(outcome === 'refund_pending' ? 2 : 0)
            await expect
                .element(finances.getByText(states.paymentPaid, { exact: true }))
                .toBeVisible()
            await expect
                .element(finances.getByText(states.paymentRefunded, { exact: true }))
                .not.toBeInTheDocument()

            expect(
                finances.getByText(eventPrice(group.seats[0]!, locale), { exact: true }).elements(),
            ).toHaveLength(outcome === 'refund_pending' ? 2 : 0)

            await expect.element(page.getByRole('timer')).not.toBeInTheDocument()
            expect(document.querySelector('a[href*="checkout"]')).toBeNull()
        },
    )

    it('сразу показывает бесплатные именные места и ID заявки в деталях без обещаний доставки', async () => {
        const { group } = groupData()
        const request = vi.fn()
        vi.stubGlobal('fetch', request)
        const screen = await render(<CabinetGroup group={group} locale={locale} />)

        for (const seat of group.seats) {
            const article = page.getByRole('rowgroup', { name: seat.participant.name, exact: true })
            await expect
                .element(article.getByText(seat.participant.email, { exact: true }))
                .toBeVisible()
            await expect
                .element(article.getByText(states.placeConfirmed, { exact: true }))
                .toBeVisible()
            expect(article.element().querySelector('details')).toBeNull()
            expect(article.element().textContent).not.toContain(seat.registrationId)
        }

        expect(screen.container.textContent).not.toContain(labels.paymentResult.emailHint)
        await expect
            .element(page.getByRole('region', { name: labels.cabinet.placeRecord.details }))
            .toMatchTextContent(group.groupId)
        expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
        expect(request).not.toHaveBeenCalled()
        await expect.element(page.getByRole('timer')).not.toBeInTheDocument()
    })

    it('сохраняет точный серверный итог отдельно от цены мест и агрегированной оплаты', async () => {
        const { group } = groupData(true)
        const screen = await render(<CabinetGroup group={group} locale={locale} />)
        const details = screen.getByRole('region', { name: labels.cabinet.placeRecord.details })
        expect(details.element().querySelector('dl > div:last-child dd')?.textContent).toBe(
            eventPrice(group, locale),
        )
        expect(BigInt(group.amountMinor)).not.toBe(
            group.seats.reduce((sum, seat) => sum + BigInt(seat.amountMinor), 0n),
        )

        for (const seat of group.seats) {
            const article = page.getByRole('rowgroup', { name: seat.participant.name, exact: true })
            await expect
                .element(article.getByText(states.placeConfirmed, { exact: true }))
                .toBeVisible()
            expect(article.element().textContent).toContain(eventPrice(seat, locale))
        }

        const finances = screen.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
        expect(finances.element().querySelectorAll('dl > div')).toHaveLength(1)
        await expect.element(finances.getByText(states.paymentPaid, { exact: true })).toBeVisible()
        await expect
            .element(
                finances.getByText(
                    eventPrice({ amountMinor: '18014398509481986', currency: 'RUB' }, locale),
                    { exact: true },
                ),
            )
            .toBeVisible()
        expect(finances.element().textContent).not.toContain(paymentId)
    })

    it.each(['created', 'uncertain', 'pending', 'failed', 'expired', 'succeeded'] as const)(
        'факт попытки %s не подтверждает серверные ожидающие места',
        async (status) => {
            const { group } = groupData(true)

            for (const seat of group.seats) {
                seat.status = 'pending_payment'
                seat.payment = [
                    payment({
                        status,
                        accountedAt: null,
                        capturedAt: status === 'succeeded' ? payment().capturedAt : null,
                        signedSuccessReceivedAt: null,
                    }),
                ]
            }

            await render(<CabinetGroup group={group} locale={locale} />)
            const expected = {
                created: states.bookingProcessing,
                uncertain: states.bookingProcessing,
                pending: states.bookingProcessing,
                failed: labels.cabinet.place.paymentFailed,
                expired: labels.cabinet.place.paymentExpired,
                succeeded: states.paymentPaid,
            }[status]

            for (const seat of group.seats) {
                const article = page.getByRole('rowgroup', {
                    name: seat.participant.name,
                    exact: true,
                })
                await expect
                    .element(article.getByText(states.bookingPending, { exact: true }))
                    .toBeVisible()
                await expect
                    .element(article.getByText(states.placeConfirmed, { exact: true }))
                    .not.toBeInTheDocument()
            }

            await expect
                .element(
                    page
                        .getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
                        .getByText(expected, { exact: true }),
                )
                .toBeVisible()
        },
    )

    it('нулевой текущий итог платной истёкшей группы не превращает места в бесплатные', async () => {
        const { group } = groupData(true)
        group.amountMinor = 0

        for (const seat of group.seats) {
            seat.status = 'expired'
            seat.payment = null
        }

        await render(<CabinetGroup group={group} locale={locale} />)

        for (const seat of group.seats) {
            const article = page.getByRole('rowgroup', { name: seat.participant.name, exact: true })
            await expect
                .element(article.getByText(states.bookingExpired, { exact: true }))
                .toBeVisible()
            expect(article.element().textContent).toContain(eventPrice(seat, locale))
        }

        const finances = page.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
        await expect
            .element(finances.getByText(labels.cabinet.place.paymentUnknown, { exact: true }))
            .toBeVisible()
        await expect
            .element(finances.getByText(labels.cabinet.place.paymentNotRequired, { exact: true }))
            .not.toBeInTheDocument()
    })

    it.each(['reserved', 'uncertain', 'succeeded', 'failed'] as const)(
        'показывает операции возврата %s с точными суммами, сохраняя статус места',
        async (status) => {
            const { group } = groupData(true)
            const seat = group.seats[0]!
            group.seats = [seat]
            seat.status = 'expired'
            seat.refund = [0, 1].map((index): CancellationRefund => ({
                refundId: `019b1000-0000-7000-8000-00000000001${index}`,
                paymentId,
                status,
                reason: index === 0 ? 'late_capture_unrestored' : 'excess_payment',
                amountMinor: '9007199254740993',
                currency: 'USD',
            }))
            seat.financial = {
                status: (
                    {
                        succeeded: 'refunded',
                        failed: 'refund_failed',
                        reserved: 'refund_pending',
                        uncertain: 'refund_pending',
                    } as const
                )[status],
                reason: null,
                payments: seat.payment!,
                refunds: seat.refund,
            }
            await render(<CabinetGroup group={group} locale={locale} />)
            const article = page.getByRole('rowgroup', { name: seat.participant.name, exact: true })
            await expect
                .element(article.getByText(states.bookingExpired, { exact: true }))
                .toBeVisible()
            const finances = page.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
            const statusLabel = {
                succeeded: states.paymentRefunded,
                failed: labels.cabinet.place.refundFailed,
                reserved: states.paymentRefundPending,
                uncertain: states.paymentRefundPending,
            }[status]
            const items = [...finances.element().querySelectorAll('dl > div')].filter(
                (field) => field.querySelector('dt')?.textContent === statusLabel,
            )
            expect(items).toHaveLength(2)

            for (const item of items) {
                expect(item.textContent).toContain(
                    {
                        succeeded: states.paymentRefunded,
                        failed: labels.cabinet.place.refundFailed,
                        reserved: states.paymentRefundPending,
                        uncertain: states.paymentRefundPending,
                    }[status],
                )
                expect(item.textContent).toContain(eventPrice(seat.refund[0]!, locale))
            }

            await expect
                .element(article.getByText(states.placeConfirmed, { exact: true }))
                .not.toBeInTheDocument()
        },
    )

    it('не объявляет возврат завершённым только по reviewStatus без подтверждённых операций', async () => {
        const { group } = groupData(true)

        for (const seat of group.seats) {
            seat.payment![0]!.reviewStatus = 'resolved_refunded'
        }

        await render(<CabinetGroup group={group} locale={locale} />)

        const finances = page.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
        await expect
            .element(finances.getByText(states.paymentRefunded, { exact: true }))
            .not.toBeInTheDocument()
        await expect
            .element(finances.getByText(labels.cabinet.place.refundNotRequired, { exact: true }))
            .not.toBeInTheDocument()
        await expect.element(finances.getByText(states.paymentPaid, { exact: true })).toBeVisible()
        expect(finances.element().querySelectorAll('dl > div')).toHaveLength(1)
    })

    it.each(['light', 'dark'])(
        'переносит длинные данные и раскрывает сведения отмены с клавиатуры: %s',
        async (theme) => {
            document.documentElement.dataset.theme = theme
            const { group } = groupData(true)
            group.seats[0]!.participant.name = 'ДлинноеИмяУчастника'.repeat(10)
            group.seats[0]!.cancellation = {
                cancellationId: '019b1000-0000-7000-8000-000000000022',
                registrationId: group.seats[0]!.registrationId,
                groupId: group.groupId,
                actorId: '019b1000-0000-7000-8000-000000000001',
                status: 'cancelled',
                cancelledAt: '2026-12-01T10:00:00Z',
                startsAtAtCancellation: group.event.startsAt,
                refundWindow: 'at_or_before_24h',
            }
            const screen = await render(
                <div style={{ width: 288 }}>
                    <CabinetGroup group={group} locale={locale} />
                </div>,
            )
            expect(screen.container.firstElementChild!.scrollWidth).toBeLessThanOrEqual(288)
            const summary = screen.container.querySelector('summary')!
            summary.focus()
            expect(document.activeElement).toBe(summary)
            await userEvent.keyboard('{Enter}')
            expect(summary.parentElement).toHaveProperty('open', true)
        },
    )
})

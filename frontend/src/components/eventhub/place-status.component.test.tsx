import type { RegistrationState } from '#/modules/registration/registration-status'

import { describe, expect, it, vi } from 'vitest'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, testSession } from '#/tests/participant-query-harness'
import {
    BookingPanel,
    MobileBookingBar,
} from '@/[locale]/(public)/events/[id]/_components/booking-panel'
import { BookingStatus } from '@/[locale]/(public)/events/[id]/_components/booking-status'
import { RegistrationCurrentState } from '@/[locale]/(public)/events/[id]/registration/_components/registration-current-state'

describe.each(['ru', 'en'] as const)('Общий статус места: %s', (locale) => {
    const labels = getMessages(locale)

    it.each([
        ['confirmed', labels.status.states.placeConfirmed, 'check', 'success'],
        ['free', labels.status.states.bookingFree, 'check', 'success'],
        ['pendingPayment', labels.status.states.bookingPending, 'clock', 'warning'],
        ['expired', labels.status.states.bookingExpired, 'clock', 'warning'],
        ['cancelled', labels.status.states.bookingCancelled, 'x', 'outline'],
    ] satisfies [RegistrationState, string, string, string][])(
        'показывает %s с подписью, скрытым префиксом и единым размером',
        async (state, text, icon, tone) => {
            const screen = await render(<PlaceStatus state={state} locale={locale} />)
            await expect.element(screen.getByText(text, { exact: true })).toBeVisible()
            const badge = screen.container.querySelector('[data-slot="badge"]')!
            expect(badge.textContent).toBe(`${labels.status.place}: ${text}`)
            expect(badge).toHaveAttribute('data-variant', tone)
            expect(badge.querySelector('.sr-only')?.textContent).toBe(`${labels.status.place}: `)
            const svg = badge.querySelector('svg')!
            expect(svg).toHaveAttribute('aria-hidden', 'true')
            expect(svg).toHaveClass(`lucide-${icon}`)
            expect(getComputedStyle(svg).width).toBe('12px')
            expect(getComputedStyle(badge).fontSize).toBe('12px')
            expect(getComputedStyle(badge).minHeight).toBe('24px')
        },
    )

    it('сохраняет статус места при смене финансового результата', async () => {
        const screen = await render(
            <BookingStatus registration="expired" payment="refundPending" locale={locale} />,
        )
        const before = screen.container.querySelector('[data-place-status]')!.outerHTML
        await screen.rerender(
            <BookingStatus registration="expired" payment="refunded" locale={locale} />,
        )
        expect(screen.container.querySelector('[data-place-status]')!.outerHTML).toBe(before)
        expect(screen.container.querySelectorAll('[data-place-status]')).toHaveLength(1)
        await expect.element(screen.getByText(labels.status.states.paymentRefunded)).toBeVisible()
        await expect
            .element(screen.getByText(labels.status.states.placeConfirmed))
            .not.toBeInTheDocument()
    })

    it('показывает все серверные состояния восстановления и ссылку на текущий маршрут заявки', async () => {
        const groupId = '019b1000-0000-7000-8000-000000000004'
        const onStartNew = vi.fn()
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                Response.json({
                    groupId,
                    eventId: 'event',
                    paymentVersion: 1,
                    amountMinor: 100,
                    currency: 'RUB',
                    holdExpiresAt: '2099-12-01T10:15:00Z',
                    seats: ['confirmed', 'pending_payment', 'cancelled', 'expired'].map(
                        (status, index) => ({
                            registrationId: `019b1000-0000-7000-8000-${String(index + 3).padStart(12, '0')}`,
                            status,
                            effectiveStatus: status,
                            amountMinor: 100,
                            currency: 'RUB',
                        }),
                    ),
                    payment: null,
                    offer: null,
                }),
            ),
        )
        const screen = await render(
            <ParticipantSessionContext
                value={{
                    ...testSession('019b1000-0000-7000-8000-000000000001'),
                }}
            >
                <RegistrationCurrentState
                    eventId="event"
                    groupId={groupId}
                    labels={labels.registration}
                    locale={locale}
                    storageUnavailable={false}
                    onStartNew={onStartNew}
                />
            </ParticipantSessionContext>,
        )
        await expect
            .element(screen.getByText(labels.status.states.placeConfirmed, { exact: true }))
            .toBeVisible()
        expect(screen.container.querySelectorAll('[data-place-status]')).toHaveLength(4)
        await expect
            .element(screen.getByText(labels.status.states.bookingExpired, { exact: true }))
            .toBeVisible()
        await expect
            .element(screen.getByText(labels.status.states.bookingCancelled, { exact: true }))
            .toBeVisible()
        await expect
            .element(screen.getByText(labels.status.states.bookingPending, { exact: true }))
            .toBeVisible()
        await expect
            .element(screen.getByRole('link', { name: labels.registration.openApplication }))
            .toHaveAttribute('href', `/${locale}/cabinet/event-registrations/${groupId}`)
        expect(onStartNew).not.toHaveBeenCalled()
    })

    it.each(['confirmed', 'pending_payment'] as const)(
        'сохраняет ссылку своего места на публичной карточке и мобильной панели: %s',
        async (status) => {
            const href = `/${locale}/cabinet/event-registrations/own-group`
            const props = {
                availability: 'closed' as const,
                available: 0,
                capacity: 100,
                locale,
                ownBooking: { status, href },
                priceLabel: '100 ₽',
                registrationHref: `/${locale}/events/event/registration`,
            }
            const screen = await render(
                <>
                    <BookingPanel {...props} />
                    <MobileBookingBar {...props} />
                </>,
            )
            const links = screen
                .getByRole('link', {
                    name: labels.registration.openApplication,
                    exact: true,
                })
                .elements()
            expect(links).toHaveLength(2)

            for (const link of links) {
                expect(link).toHaveAttribute('href', href)
                expect(
                    link.parentElement
                        ?.querySelector('[data-place-status]')
                        ?.getAttribute('data-place-status'),
                ).toBe(status === 'confirmed' ? 'confirmed' : 'pendingPayment')
            }

            expect(screen.container.querySelector('a[href$="/registration"]')).toBeNull()
        },
    )
})

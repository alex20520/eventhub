import type { GroupPaymentStatusResponse, MyRegistrationGroupResponse } from '@repo/api'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const baseURL = process.env.PLACE_STATUS_BASE_URL ?? 'http://localhost:3101'
const groupId = '019b1000-0000-7000-8000-000000000004'

test.use({ baseURL })

// oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
for (const locale of ['ru', 'en'] as const) {
    test(`единый статус места на действующих маршрутах: ${locale}`, async ({ context, page }) => {
        test.setTimeout(90_000)
        const labels = getMessages(locale)
        await page.setViewportSize(
            locale === 'ru' ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
        )

        const routes = [
            { path: '/events/catalog-closed', token: 'cabinet-own-confirmed', state: 'confirmed' },
            { path: '/cabinet', token: 'cabinet-own-confirmed', state: 'confirmed' },
            {
                path: `/cabinet/event-registrations/${groupId}`,
                token: 'cabinet-place-free',
                state: 'confirmed',
            },
            {
                path: `/cabinet/event-registrations/${groupId}`,
                token: 'cabinet-group-free',
                state: 'confirmed',
            },
            {
                path: `/event-registrations/${groupId}/checkout`,
                token: 'cabinet-group-checkout',
                state: 'pendingPayment',
            },
        ]

        for (const route of routes) {
            await context.addCookies([
                {
                    name: 'eventhub-participant-session',
                    value: route.token,
                    url: baseURL,
                    httpOnly: true,
                    sameSite: 'Lax',
                },
            ])

            if (route.state === 'pendingPayment') {
                const response = await page.request.get(
                    `/api/participant/registration-groups/${groupId}?locale=${locale}`,
                    {
                        headers: {
                            'x-participant-owner-id': '019b1000-0000-7000-8000-000000000001',
                        },
                    },
                )
                expect(response.status()).toBe(200)
                const { group } = (await response.json()) as MyRegistrationGroupResponse
                const snapshot: GroupPaymentStatusResponse = {
                    groupId,
                    eventId: group.eventId,
                    paymentVersion: 3,
                    amountMinor: group.amountMinor,
                    currency: group.currency,
                    holdExpiresAt: group.holdExpiresAt,
                    seats: group.seats.map((seat) => ({
                        registrationId: seat.registrationId,
                        status: seat.status,
                        effectiveStatus: seat.status,
                        amountMinor: seat.amountMinor,
                        currency: seat.currency,
                    })),
                    payment: null,
                    offer: null,
                }
                await page.route(
                    `**/api/participant/registration-groups/${groupId}/payment-status`,
                    async (request) => request.fulfill({ json: snapshot }),
                )
            }

            await page.goto(`/${locale}${route.path}`)
            const badge = page
                .locator(`[data-place-status="${route.state}"]`)
                .filter({ visible: true })
                .first()
            await expect(badge, route.path).toBeVisible({ timeout: 20_000 })
            await expect(badge).toContainText(`${labels.status.place}:`)
            await expect(badge).toContainText(
                route.state === 'confirmed'
                    ? labels.status.states.placeConfirmed
                    : labels.status.states.bookingPending,
            )
            await expect(badge.locator('svg')).toHaveAttribute('aria-hidden', 'true')
            await expect(badge).toHaveCSS('font-size', '12px')
            await expect(badge.locator('svg')).toHaveCSS('width', '12px')
            await expect(page.getByRole('main')).toBeVisible()
        }

        await page.goto(`/${locale}/event-registrations/${groupId}/result`)
        await expect(page).toHaveURL(
            `/${locale}/cabinet/event-registrations/${groupId}?paymentReturn=1`,
        )
        await expect(page.locator('[data-place-status="pendingPayment"]').first()).toBeVisible()
    })
}

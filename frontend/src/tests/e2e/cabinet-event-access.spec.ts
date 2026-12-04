import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const baseURL = process.env.CABINET_PLACE_BASE_URL ?? 'http://localhost:3101'

test.use({ baseURL, timezoneId: 'America/Los_Angeles' })

const groupId = '019b1000-0000-7000-8000-000000000004'

for (const locale of ['ru', 'en'] as const) {
    // oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
    for (const scenario of [
        'confirmed',
        'pending',
        'cancelled',
        'expired',
        'representative',
    ] as const) {
        test(`открывает снятое событие через общую сессию: ${scenario}, ${locale}`, async ({
            context,
            page,
        }, testInfo) => {
            test.setTimeout(60_000)
            const labels = getMessages(locale)
            const token = `cabinet-event-${scenario}`
            await context.addCookies([
                {
                    name: 'eventhub-participant-session',
                    value: token,
                    url: baseURL,
                    httpOnly: true,
                    sameSite: 'Lax',
                },
            ])
            await page.setViewportSize(
                locale === 'ru' ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
            )
            const mutations: string[] = []
            const exposedCredentials: string[] = []
            page.on('request', (request) => {
                if (
                    new URL(request.url()).pathname.startsWith('/api/participant/') &&
                    request.method() !== 'GET'
                ) {
                    mutations.push(request.url())
                }

                if (
                    request.headers().authorization !== undefined ||
                    request.url().includes(token)
                ) {
                    exposedCredentials.push(request.url())
                }
            })
            await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
            const main = page.getByRole('main')
            await expect(main.getByText(labels.event.unpublished, { exact: true })).toBeVisible()
            await expect(main.getByText('Asia/Kamchatka', { exact: true })).toBeVisible()
            const details = main.getByRole('region', { name: labels.cabinet.placeRecord.details })
            await expect(details).toContainText('11:30')
            await expect(details).toContainText('UTC+12')
            await expect(
                main.getByText(labels.cabinet.eventDetails.endsAt, { exact: true }),
            ).toHaveCount(0)
            const email =
                scenario === 'representative' ? 'colleague-a@example.test' : 'cabinet@example.test'
            await expect(main.getByText(email, { exact: true })).toBeVisible()
            const status = {
                confirmed: labels.status.states.placeConfirmed,
                pending: labels.status.states.bookingPending,
                cancelled: labels.status.states.bookingCancelled,
                expired: labels.status.states.bookingExpired,
                representative: labels.status.states.placeConfirmed,
            }[scenario]
            await expect(
                main.getByRole('region', { name: labels.status.place, exact: true }),
            ).toContainText(status)
            const link = main.getByRole('link', { name: labels.cabinet.openEvent, exact: true })
            await expect(link).toHaveAttribute('href', `/${locale}/events/cabinet-unpublished`)
            await link.click()
            await expect(page).toHaveURL(`/${locale}/events/cabinet-unpublished`)
            const allowed = scenario === 'confirmed' || scenario === 'pending'

            if (allowed) {
                await expect(
                    main.getByRole('heading', {
                        name: 'Русское название без перевода',
                        exact: true,
                    }),
                ).toBeVisible()
                await expect(
                    main.getByText('Full details allowed by the event API', { exact: true }),
                ).toBeVisible()
            } else {
                await expect(
                    main.getByRole('heading', { name: labels.event.unpublished, exact: true }),
                ).toBeVisible()
                await expect(
                    main.getByText('Full details allowed by the event API', { exact: true }),
                ).toHaveCount(0)
                await expect(
                    main.getByText(email, { exact: true }).filter({ visible: true }),
                ).toHaveCount(0)
            }

            await expect(main.locator('a[href$="/registration"]')).toHaveCount(0)
            await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
            expect(await page.content()).not.toContain(token)
            expect(exposedCredentials).toEqual([])
            expect(mutations).toEqual([])
            await page.screenshot({
                path: testInfo.outputPath(`cabinet-event-${scenario}-${locale}.png`),
                fullPage: true,
            })
        })
    }
}

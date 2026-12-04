import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const baseURL = process.env.PLAYWRIGHT_OWN_PLACE_URL ?? 'http://localhost:3101'

test.use({ baseURL })

const groupId = '019b1000-0000-7000-8000-000000000004'

for (const locale of ['ru', 'en'] as const) {
    // oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
    for (const isGroupAuthor of [false, true]) {
        test(`ссылка своего места открывает канонический groupId: ${locale}, представитель=${String(isGroupAuthor)}`, async ({
            context,
            page,
        }) => {
            const labels = getMessages(locale)
            const href = `/${locale}/cabinet/event-registrations/${groupId}`
            await context.addCookies([
                {
                    name: 'eventhub-participant-session',
                    value: isGroupAuthor ? 'cabinet-own-confirmed' : 'cabinet-group-member',
                    url: baseURL,
                    httpOnly: true,
                    sameSite: 'Lax',
                },
            ])

            await page.goto(`/${locale}/events/catalog-closed`)
            const link = page.getByRole('link', {
                name: labels.registration.openApplication,
                exact: true,
            })
            await expect(link).toHaveAttribute('href', href, { timeout: 15_000 })
            await link.click()
            await expect(page).toHaveURL(href, { timeout: 15_000 })
            const main = page.getByRole('main')
            await expect(
                main.getByRole('heading', {
                    name: locale === 'ru' ? 'Событие кабинета' : 'Cabinet event',
                    level: 1,
                    exact: true,
                }),
            ).toBeVisible()
            await expect(main.getByText('cabinet@example.test', { exact: true })).toBeVisible()
            const groupLink = main.getByRole('link', {
                name: labels.cabinet.paymentsAndRefunds,
                exact: true,
            })

            await expect(groupLink).toHaveCount(0)

            await page.reload()
            await expect(page).toHaveURL(href)
            await expect(main.getByText('cabinet@example.test', { exact: true })).toBeVisible()
        })
    }
}

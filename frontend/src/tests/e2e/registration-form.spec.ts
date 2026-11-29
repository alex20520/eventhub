import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101', viewport: { width: 320, height: 700 } })

// oxlint-disable-next-line vitest/prefer-each -- Playwright uses a loop for parameterized tests.
for (const locale of ['ru', 'en'] as const) {
    test(`открывает форму после проверки сессии и сохраняет локаль и строки на ${locale}`, async ({
        page,
    }) => {
        const labels = getMessages(locale)
        let authenticated = false
        const mutations: string[] = []
        await page.route('**/api/participant/**', async (route) => {
            const request = route.request()

            if (request.method() !== 'GET') {
                mutations.push(request.url())
            }

            await route.fulfill({
                status: authenticated ? 200 : 401,
                contentType: 'application/json',
                body: JSON.stringify(
                    authenticated
                        ? { user: { id: 'participant-one' } }
                        : { error: { code: 'unauthorized' } },
                ),
            })
        })
        await page.goto(`/${locale}/events/catalog-one/registration`)
        await expect(
            page.getByRole('textbox', { name: labels.auth.email, exact: true }),
        ).toBeVisible()
        await expect(page.getByRole('form', { name: labels.registration.title })).toHaveCount(0)

        authenticated = true
        await page.evaluate(() => sessionStorage.clear())
        await page.reload()
        const form = page.getByRole('form', { name: labels.registration.title })
        await expect(form).toBeVisible()
        await expect(page.locator('html')).toHaveAttribute('lang', locale)
        await expect(
            page.getByRole('link', { name: labels.registration.backToEvent }),
        ).toHaveAttribute('href', `/${locale}/events/catalog-one`)
        await form.getByRole('radio', { name: labels.registration.group, exact: true }).check()
        await form
            .getByRole('textbox', { name: labels.registration.name, exact: true })
            .fill('Colleague')
        await form
            .getByRole('textbox', { name: labels.registration.email, exact: true })
            .fill('colleague@example.com')
        await form.getByRole('button', { name: labels.registration.add }).click()
        await expect(
            form.getByRole('textbox', { name: labels.registration.name, exact: true }).nth(1),
        ).toBeFocused()
        await expect(
            form.getByRole('textbox', { name: labels.registration.email, exact: true }).nth(0),
        ).toHaveValue('colleague@example.com')
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
        ).toBe(true)
        expect(mutations).toEqual([])
        await expect(page).toHaveURL(`/${locale}/events/catalog-one/registration`)
    })

    test(`исправляет и удаляет локальный повтор email на ${locale}`, async ({ page }) => {
        const labels = getMessages(locale)
        await page.route('**/api/participant/session', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ user: { id: 'participant-one' } }),
            })
        })
        await page.goto(`/${locale}/events/catalog-one/registration`)
        const form = page.getByRole('form', { name: labels.registration.title })
        await expect(form).toBeVisible()
        await form.getByRole('radio', { name: labels.registration.group, exact: true }).check()

        const emails = form.getByRole('textbox', { name: labels.registration.email, exact: true })
        await emails.nth(0).fill('Person@example.com')
        await form.getByRole('button', { name: labels.registration.add }).click()
        await emails.nth(1).fill(' person@EXAMPLE.com ')
        await expect(emails.nth(0)).toHaveAccessibleDescription(labels.registration.emailDuplicate)
        await expect(emails.nth(1)).toHaveAccessibleDescription(labels.registration.emailDuplicate)

        await emails.nth(1).fill('other@example.com')
        await expect(emails.nth(0)).toHaveAttribute('aria-invalid', 'false')
        await expect(emails.nth(1)).toHaveAttribute('aria-invalid', 'false')
        await expect(emails.nth(0)).toHaveValue('Person@example.com')
        await expect(emails.nth(1)).toHaveValue('other@example.com')

        await emails.nth(1).fill('person@example.com')
        await expect(emails.nth(0)).toHaveAccessibleDescription(labels.registration.emailDuplicate)
        await form
            .getByRole('button', { name: labels.registration.remove.replace('{number}', '2') })
            .click()
        await expect(emails.nth(0)).toHaveAttribute('aria-invalid', 'false')
        await expect(emails.nth(0)).toHaveValue('Person@example.com')
    })
}

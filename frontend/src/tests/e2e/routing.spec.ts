import { expect, test } from '@playwright/test'

test('общая оболочка единична, запись остаётся публичной со встроенным входом', async ({
    context,
}) => {
    await context.route('**/api/participant/session', async (route) =>
        route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
    )

    for (const path of ['/en', '/en/events/catalog-one/registration']) {
        const page = await context.newPage()
        await page.goto(path)
        await expect(page.getByRole('banner')).toHaveCount(1)
        await expect(page.getByRole('contentinfo')).toHaveCount(1)
        await expect(page.getByRole('main')).toHaveCount(1)
        await expect(page.locator('a[href="#main-content"]')).toHaveCount(1)

        if (path.endsWith('/registration')) {
            await expect(page.getByRole('textbox', { name: 'Email address' })).toBeVisible()
            expect(new URL(page.url()).pathname).toBe(path)
        }

        await page.close()
    }
})

test('анонимный кабинет показывает вход перед заглушкой', async ({ page }) => {
    await page.route('**/api/participant/session', async (route) =>
        route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
    )
    await page.goto('/en/cabinet')
    await expect(page.getByRole('textbox', { name: 'Email address' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'My events', exact: true })).toHaveCount(0)
    await expect(page).toHaveURL('/en/cabinet')
})

test('кабинет открывается после проверки сессии', async ({ page }) => {
    await page.route('**/api/participant/session', async (route) =>
        route.fulfill({ json: { user: { id: 'fixture-owner' } } }),
    )
    await page.goto('/en/cabinet')
    await expect(page.getByRole('heading', { name: 'My events', exact: true })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Sign out' })).toBeVisible()
})

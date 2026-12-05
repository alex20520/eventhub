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

test('анонимный кабинет открывает общий вход с возвратом', async ({ page }) => {
    await page.route('**/api/participant/session', async (route) =>
        route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
    )
    await page.goto('/en/cabinet')
    await expect(page.getByRole('textbox', { name: 'Email address' })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'My events', exact: true })).toHaveCount(0)
    expect(new URL(page.url()).pathname).toBe('/en/auth')
    expect(new URL(page.url()).searchParams.get('returnTo')).toBe('/en/cabinet')
})

test('кабинет открывается после проверки сессии', async ({ context, page }) => {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: 'cabinet-owner',
            url: 'http://localhost:3101',
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
    await page.goto('/en/cabinet')
    await expect(page.getByRole('heading', { name: 'My events', exact: true })).toBeVisible()
    await expect(page.getByRole('main').getByRole('button', { name: 'Sign out' })).toHaveCount(0)
    await page.getByRole('button', { name: 'Account menu' }).click()
    await expect(page.getByRole('menuitem', { name: 'Sign out' })).toBeVisible()
})

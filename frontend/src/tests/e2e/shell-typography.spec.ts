import { expect, test } from '@playwright/test'

test.use({ baseURL: 'http://localhost:3101' })

test('переключает EN → RU и сохраняет фильтры, URL и перевод', async ({ page }) => {
    test.setTimeout(90_000)
    await page.goto('/en?city=moscow&topic=frontend&page_size=3')
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(/Meet/)
    const timings: { durationMs: number; locale: string }[] = []

    for (const locale of ['ru', 'en', 'ru']) {
        const name = locale === 'ru' ? 'RU, Русский' : 'EN, English'
        const startedAt = Date.now()
        await page.getByRole('button', { name, exact: true }).click()
        await expect(page).toHaveURL(`/${locale}?city=moscow&topic=frontend&page_size=3`, {
            timeout: 30_000,
        })
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            locale === 'ru' ? /Встречайтесь/ : /Meet/,
            { timeout: 15_000 },
        )
        await expect(page.locator('html')).toHaveAttribute('lang', locale)
        await expect(page.locator('#catalog-city:visible option:checked')).toHaveText(
            locale === 'ru' ? 'Москва' : 'Moscow',
        )
        await expect(page.getByRole('button', { name, exact: true })).toBeEnabled()
        timings.push({ locale, durationMs: Date.now() - startedAt })
    }

    await test.info().attach('locale-timings', {
        body: JSON.stringify(timings),
        contentType: 'application/json',
    })
})

for (const locale of ['ru', 'en']) {
    for (const theme of ['light', 'dark']) {
        // oxlint-disable-next-line vitest/prefer-each -- Playwright не предоставляет test.each.
        for (const width of [390, 1440]) {
            test(`сохраняет оболочку 404/500 и сбрасывает контекст после перехода: ${locale} ${theme} ${width}`, async ({
                page,
            }) => {
                test.setTimeout(120_000)
                await page.setViewportSize({ width, height: 900 })
                await page.addInitScript(
                    (initialTheme) => localStorage.setItem('eventhub:theme', initialTheme),
                    theme,
                )
                const language = page
                    .getByRole('banner')
                    .getByRole('button', { name: 'RU, Русский' })
                const logo = page
                    .getByRole('banner')
                    .getByRole('link', { name: 'EventHub', exact: true })
                const systemState = page.locator('[data-eventhub-system-state]:visible')

                for (const path of [
                    '/events/catalog-missing',
                    '/events/catalog-error',
                    '/unknown-route',
                ]) {
                    await page.goto(`/${locale}${path}`)
                    await expect(systemState).toBeVisible()
                    await expect(language).toHaveCSS('font-size', '12px')
                    await expect(language).toHaveCSS('line-height', '16px')
                    await expect(language).toHaveCSS('font-weight', '800')
                    await logo.click()
                    await expect(page).toHaveURL(`/${locale}`, { timeout: 30_000 })
                    await expect(systemState).toHaveCount(0)
                    await expect(language).toHaveCSS('font-size', '14px')
                    await expect(language).toHaveCSS('line-height', '20px')
                    await expect(language).toHaveCSS('font-weight', '700')
                    await page.goBack()
                    await expect(page).toHaveURL(`/${locale}${path}`)
                    await expect(systemState).toBeVisible()
                    await expect(language).toHaveCSS('font-size', '12px')
                    await page.goForward()
                    await expect(page).toHaveURL(`/${locale}`)
                    await expect(language).toHaveCSS('font-size', '14px')
                }
            })
        }
    }
}

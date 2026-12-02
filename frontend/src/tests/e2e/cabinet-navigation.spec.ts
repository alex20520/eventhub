import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101' })

test.beforeEach(async ({ context }) => {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: 'cabinet-navigation',
            url: 'http://localhost:3101',
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
})

test('клавиатурная пагинация и смена языка сохраняют period/page', async ({ page }) => {
    await page.goto('/ru/cabinet?period=past&page=2')
    const main = page.getByRole('main')
    const next = main.getByRole('link', { name: 'Страница 3 из 3' })
    await main.getByRole('link', { name: 'Страница 2 из 3' }).focus()
    await page.keyboard.press('Tab')
    await expect(next).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL('/ru/cabinet?period=past&page=3')
    await page.getByRole('button', { name: 'EN, English' }).click()
    await expect(page).toHaveURL('/en/cabinet?period=past&page=3')
    await expect(main.getByRole('heading', { name: 'en: past, page 3' })).toBeVisible()
    await expect(
        main.getByRole('link', { name: getMessages('en').cabinet.viewPast }),
    ).toHaveAttribute('aria-current', 'page')
    await page.getByRole('button', { name: 'RU, Русский' }).click()
    await expect(page).toHaveURL('/ru/cabinet?period=past&page=3')
    await expect(main.getByRole('heading', { name: 'ru: past, page 3' })).toBeVisible()
})

// oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
for (const locale of ['ru', 'en'] as const) {
    const labels = getMessages(locale).cabinet

    test(`сохраняет серверные period/page при reload, смене раздела и возврате из деталей: ${locale}`, async ({
        page,
    }) => {
        const initial = `/${locale}/cabinet?period=past&page=2`
        const main = page.getByRole('main')
        await page.goto(initial)
        await expect(
            main.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 2` }),
        ).toBeVisible()
        await page.reload()
        await expect(
            main.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 2` }),
        ).toBeVisible()

        await main.getByRole('link', { name: labels.nextPage }).click()
        await expect(page).toHaveURL(`/${locale}/cabinet?period=past&page=3`)
        await expect(
            main.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 3` }),
        ).toBeVisible()
        await expect(main.getByRole('link', { name: labels.nextPage })).toHaveCount(0)
        await main.getByRole('link', { name: labels.previousPage }).click()
        await expect(page).toHaveURL(initial)

        await main.getByRole('link', { name: labels.viewCurrent }).click()
        await expect(page).toHaveURL(`/${locale}/cabinet?period=current`)
        await expect(
            main.getByRole('link', { name: `${labels.viewDetails}: ${locale}: current, page 1` }),
        ).toBeVisible()
        await page.goBack()
        await expect(page).toHaveURL(initial)
        await main
            .getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 2` })
            .click()
        await expect(page).toHaveURL(new RegExp(`/${locale}/cabinet/registrations/`))
        await expect(
            main.getByText(locale === 'ru' ? 'Событие кабинета' : 'Cabinet event'),
        ).toBeVisible()
        await page.goBack()
        await expect(page).toHaveURL(initial)
        await expect(
            main.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 2` }),
        ).toBeVisible()
        await main
            .getByRole('link', { name: `${labels.openEvent}: ${locale}: past, page 2` })
            .click()
        await expect(page).toHaveURL(`/${locale}/events/catalog-one`, { timeout: 15_000 })
        await expect(
            main.getByRole('heading', {
                name: locale === 'ru' ? 'Русское событие' : 'English event',
                level: 1,
            }),
        ).toBeVisible()
    })

    test(`канонизирует невалидные параметры с сохранением допустимого соседа и локали: ${locale}`, async ({
        page,
    }) => {
        await page.goto(`/${locale}/cabinet?period=past&page=2147483648&page_size=100`)
        await expect(page).toHaveURL(`/${locale}/cabinet?period=past`)
        await expect(
            page.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 1` }),
        ).toBeVisible()

        await page.goto(`/${locale}/cabinet?period=past&period=current&page=2`)
        await expect(page).toHaveURL(`/${locale}/cabinet?page=2`)
        await expect(
            page.getByRole('link', { name: `${labels.viewDetails}: ${locale}: current, page 2` }),
        ).toBeVisible()

        await page.goto(`/${locale}/cabinet?period=past&page=2&page=3`)
        await expect(page).toHaveURL(`/${locale}/cabinet?period=past`)
        await expect(
            page.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 1` }),
        ).toBeVisible()
    })

    test(`оставляет пустую страницу с ненулевым totalItems до явного перехода: ${locale}`, async ({
        page,
    }) => {
        const target = `/${locale}/cabinet?period=past&page=9`
        await page.goto(target)
        await expect(page.getByText(labels.emptyPage)).toBeVisible()
        await expect(page).toHaveURL(target)
        await expect(page.getByText(labels.emptyPastTitle)).toHaveCount(0)
        await page.getByRole('link', { name: labels.firstPage }).click()
        await expect(page).toHaveURL(`/${locale}/cabinet?period=past`)
        await expect(
            page.getByRole('link', { name: `${labels.viewDetails}: ${locale}: past, page 1` }),
        ).toBeVisible()
    })
}

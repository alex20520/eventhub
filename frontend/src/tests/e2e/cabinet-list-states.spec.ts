import type { BrowserContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101' })

async function setSession(context: BrowserContext, token: string) {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: token,
            url: 'http://localhost:3101',
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
}

async function expectNoOverflow(page: Page) {
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(
        await page.evaluate(() => window.innerWidth),
    )
}

test('показывает в списке группу представителя с одним коллегой', async ({ context, page }) => {
    await setSession(context, 'cabinet-event-representative')
    await page.goto('/ru/cabinet')
    const main = page.getByRole('main')
    await expect(main.getByText(getMessages('ru').cabinet.list.groupRepresentative)).toBeVisible()
    const colleague = main.getByRole('listitem').getByRole('listitem')
    await expect(colleague).toHaveCount(1)
    await expect(colleague.getByText('colleague-a@example.test')).toBeVisible()
    await expect(colleague.getByText('Colleague Alpha')).toBeVisible()
    await expect(
        colleague.getByText(getMessages('ru').status.states.placeConfirmed, { exact: false }),
    ).toBeVisible()
})

test('после успешного повторного чтения кнопка повтора исчезает', async ({ context, page }) => {
    await setSession(context, 'cabinet-list-malformed')
    const labels = getMessages('ru').cabinet
    await page.goto('/ru/cabinet')
    const main = page.getByRole('main')
    await expect(main.getByRole('alert')).toHaveText(labels.failed)
    await page.route('**/api/participant/cabinet-events?*', async (route) => {
        expect(route.request().method()).toBe('GET')
        await route.fulfill({
            json: {
                items: [],
                groups: {},
                counts: { current: 0, past: 0, cancelled: 0 },
                profile: { email: 'cabinet@example.test', name: null },
                pagination: { page: 1, pageSize: 20, totalItems: 0 },
            },
        })
    })
    await main.getByRole('button', { name: labels.retryRead }).click()
    await expect(main.getByRole('heading', { name: labels.emptyCurrentTitle })).toBeVisible()
    await expect(main.getByRole('button', { name: labels.retryRead })).toHaveCount(0)
})

// oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
for (const locale of ['ru', 'en'] as const) {
    const labels = getMessages(locale)

    for (const width of [390, 1440]) {
        test.describe(`${locale}, ${width}px`, () => {
            test.use({ viewport: { width, height: 900 } })

            for (const period of ['current', 'past'] as const) {
                test(`пустой ${period}: ссылки и текст относятся только к периоду`, async ({
                    context,
                    page,
                }, testInfo) => {
                    await setSession(context, 'cabinet-list-empty')
                    await page.goto(`/${locale}/cabinet?period=${period}&page=3`)
                    const main = page.getByRole('main')
                    const isCurrent = period === 'current'
                    const title = isCurrent
                        ? labels.cabinet.emptyCurrentTitle
                        : labels.cabinet.emptyPastTitle
                    const description = isCurrent
                        ? labels.cabinet.emptyCurrentDescription
                        : labels.cabinet.emptyPastDescription
                    await expect(main.getByRole('heading', { name: title })).toBeVisible()
                    await expect(main.getByText(description, { exact: true })).toBeVisible()
                    const other = main.getByRole('tab', {
                        name: isCurrent
                            ? labels.cabinet.periods.past
                            : labels.cabinet.periods.current,
                    })
                    await expect(main.getByRole('alert')).toHaveCount(0)
                    await expect(page.locator('meta[name="robots"]')).toHaveAttribute(
                        'content',
                        /noindex/,
                    )
                    await expect(page).toHaveTitle(`${labels.cabinet.title} · EventHub`)
                    await expectNoOverflow(page)
                    const active = main.getByRole('tab', {
                        name: isCurrent
                            ? labels.cabinet.periods.current
                            : labels.cabinet.periods.past,
                    })
                    await expect(active).toHaveAttribute('aria-selected', 'true')
                    await active.focus()
                    await page.keyboard.press(isCurrent ? 'ArrowRight' : 'ArrowLeft')
                    await expect(other).toBeFocused()
                    await page.screenshot({
                        path: testInfo.outputPath('empty.png'),
                        fullPage: true,
                    })
                    await other.click()
                    await expect(page).toHaveURL(
                        `/${locale}/cabinet?period=${isCurrent ? 'past' : 'current'}`,
                    )
                })
            }

            test('единый скелетон при серверном чтении и проверке сессии, reduced motion', async ({
                context,
                page,
            }, testInfo) => {
                await setSession(context, 'cabinet-list-slow')
                await page.emulateMedia({ reducedMotion: 'reduce' })

                let releaseSession = () => {}

                const sessionGate = new Promise<void>((resolve) => {
                    releaseSession = resolve
                })
                let sessionRequested = false
                await page.route('**/api/participant/session', async (route) => {
                    sessionRequested = true
                    await sessionGate
                    await route.continue()
                })

                try {
                    await page.goto(`/${locale}/cabinet`, { waitUntil: 'commit' })
                    const main = page.getByRole('main')
                    const loading = main.locator('[data-cabinet-list-loading]')
                    await expect(loading).toBeVisible()
                    await expect(loading).toHaveText(labels.cabinet.loading)
                    await expect(loading.locator('.sr-only')).toHaveCSS('position', 'absolute')
                    await expect(main.getByText(labels.auth.checkingSession)).toHaveCount(0)
                    await expect(main.getByText(/Cabinet event|Событие кабинета/)).toHaveCount(0)
                    const skeleton = await loading.innerHTML()
                    await page.screenshot({ path: testInfo.outputPath('server-loading.png') })
                    await expect.poll(() => sessionRequested).toBe(true)
                    await expect(loading).toBeVisible()
                    expect(await loading.innerHTML()).toBe(skeleton)
                    expect(await loading.textContent()).not.toMatch(/@|Cabinet participant/)
                    const animations = await loading
                        .locator('[data-slot="skeleton"]')
                        .evaluateAll((elements) =>
                            elements.map((element) => getComputedStyle(element).animationName),
                        )
                    expect(animations.length).toBeGreaterThan(0)
                    expect(animations.every((animation) => animation === 'none')).toBe(true)
                    const shapesFit = await loading.evaluate((element) => {
                        const container = element.getBoundingClientRect()
                        return [...element.querySelectorAll('[data-slot="skeleton"]')].every(
                            (shape) => {
                                const bounds = shape.getBoundingClientRect()
                                return (
                                    bounds.left >= container.left && bounds.right <= container.right
                                )
                            },
                        )
                    })
                    expect(shapesFit).toBe(true)
                    await expectNoOverflow(page)
                    await page.screenshot({ path: testInfo.outputPath('session-loading.png') })
                } finally {
                    releaseSession()
                }

                await expect(
                    page
                        .getByRole('main')
                        .getByText(locale === 'ru' ? 'Событие кабинета' : 'Cabinet event', {
                            exact: true,
                        }),
                ).toBeVisible()
                await expect(page.locator('[data-cabinet-list-loading]')).toHaveCount(0)
            })
        })
    }

    test(`пустая страница с totalItems>0 не означает отсутствие событий: ${locale}`, async ({
        context,
        page,
    }) => {
        await setSession(context, 'cabinet-list-empty-page')
        await page.goto(`/${locale}/cabinet?period=past&page=3`)
        const main = page.getByRole('main')
        await expect(main.getByText(labels.cabinet.emptyPage, { exact: true })).toBeVisible()
        await expect(main.getByText(labels.cabinet.emptyPastTitle, { exact: true })).toHaveCount(0)
        const first = main.getByRole('link', { name: labels.cabinet.firstPage })
        await expect(first).toHaveAttribute('href', `/${locale}/cabinet?period=past`)
        await first.click()
        await expect(
            main.getByText(locale === 'ru' ? 'Событие кабинета' : 'Cabinet event', {
                exact: true,
            }),
        ).toBeVisible()
    })

    // oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
    for (const token of ['cabinet-read-error', 'cabinet-list-malformed']) {
        test(`ошибка списка не маскируется пустым состоянием: ${locale}/${token}`, async ({
            context,
            page,
        }) => {
            await setSession(context, token)
            await page.goto(`/${locale}/cabinet`)
            const main = page.getByRole('main')
            await expect(main.getByRole('alert')).toHaveText(labels.cabinet.failed)
            await expect(main.getByText(labels.cabinet.emptyCurrentTitle)).toHaveCount(0)
            await expect(main.getByText(labels.cabinet.emptyPastTitle)).toHaveCount(0)
        })
    }

    test(`401 сервера и клиента не показывает пустой кабинет: ${locale}`, async ({
        context,
        page,
    }) => {
        await setSession(context, 'cabinet-read-expired')
        await page.goto(`/${locale}/cabinet?period=past`)
        await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
        expect(new URL(page.url()).searchParams.get('returnTo')).toBe(
            `/${locale}/cabinet?period=past`,
        )
        await page.evaluate(() => sessionStorage.clear())
        await setSession(context, 'cabinet-list-empty')
        await page.route('**/api/participant/session', async (route) =>
            route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
        )
        await page.goto(`/${locale}/cabinet`)
        const main = page.getByRole('main')
        await expect(main.getByText(labels.auth.sessionExpired)).toBeVisible()
        await expect(main.getByText(labels.cabinet.emptyCurrentTitle)).toHaveCount(0)
        await expect(main.getByText(labels.cabinet.emptyPastTitle)).toHaveCount(0)
    })
}

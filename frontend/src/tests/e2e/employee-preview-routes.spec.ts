import type { BrowserContext } from '@playwright/test'

import { expect as playwrightExpect, test } from '@playwright/test'
import { zEmployeeOccupancySummary, zGetSessionResponse } from '@repo/api/schemas'

import { getMessages } from '#/i18n/messages'

/* oxlint-disable vitest/prefer-each -- Playwright не предоставляет test.each. */

const expect = playwrightExpect.configure({ timeout: 30_000 })
const baseURL = process.env.EMPLOYEE_PREVIEW_ROUTES_URL ?? 'http://localhost:3101'
test.use({ baseURL })

async function setSession(context: BrowserContext, token = 'cabinet-employee-organizer') {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: token,
            url: baseURL,
            httpOnly: true,
        },
    ])
}

for (const locale of ['ru', 'en'] as const) {
    const labels = getMessages(locale)
    const target = `/${locale}/management/events/cabinet-event/occupancy-summary`

    for (const scope of ['organizer', 'admin'] as const) {
        test(`${locale}: серверная ссылка из ${scope}, прямой маршрут и noindex`, async ({
            context,
            page,
        }) => {
            test.setTimeout(90_000)
            await setSession(context, `cabinet-employee-${scope}`)

            for (const path of [
                `/${locale}/${scope}`,
                `/${locale}/${scope}/events/cabinet-event/participants`,
            ]) {
                await page.goto(path)
                const link = page.getByRole('link', {
                    name: labels.management.occupancySummary,
                    exact: true,
                })
                await expect(link).toHaveAttribute('href', target)
                await link.click()
                await expect(
                    page.getByRole('heading', { name: labels.management.occupancySummary }),
                ).toBeVisible()
                await expect(
                    page.getByRole('main').getByText('cabinet-event', { exact: true }),
                ).toBeVisible()
            }

            const response = await page.goto(target)
            await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
            expect(response?.headers()['cache-control']).toContain('no-store')
            expect(await response?.text()).not.toContain(`cabinet-employee-${scope}`)

            if (scope === 'admin') {
                const session = await page.request.get('/api/participant/session')
                const body = zGetSessionResponse.parse(await session.json())
                expect(body.user.roles).toContain('ROLE_ADMIN')
                expect(body.user.roles).toContain('ROLE_EMPLOYEE')
                expect(body.user.roles).not.toContain('ROLE_ORGANIZER')
            }
        })
    }

    test(`${locale}: общий вход сохраняет прямой URL сводки`, async ({ page }) => {
        test.setTimeout(90_000)
        await page.goto(target)
        await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
        expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
        await page
            .getByRole('textbox', { name: labels.auth.email })
            .fill('cabinet-employee-organizer@example.test')
        await page.getByRole('button', { name: labels.auth.sendCode }).click()
        await page.getByRole('textbox', { name: labels.auth.code }).fill('012345')
        await page.getByRole('button', { name: labels.auth.verifyCode }).click()
        await expect(page).toHaveURL(target)
        await expect(
            page.getByRole('main').getByText('cabinet-event', { exact: true }),
        ).toBeVisible()
    })

    for (const [id, message] of [
        ['preview-disabled', labels.management.summaryUnavailable],
        ['preview-denied', labels.management.summaryForbidden],
        ['preview-missing', labels.management.missingEvent],
        ['preview-error', labels.management.summaryFailed],
    ] as const) {
        test(`${locale}: прямой URL различает ${id}`, async ({ context, page }) => {
            await setSession(context)
            const response = await page.goto(
                `/${locale}/management/events/${id}/occupancy-summary?employee=true`,
            )
            await expect(page.getByRole('main').getByRole('alert')).toHaveText(message)
            await expect(page.getByRole('main').locator('dl')).toHaveCount(0)
            await expect(
                page.getByRole('main').getByRole('link', { name: labels.cabinet.back }),
            ).toBeVisible()
            expect(await response?.text()).not.toMatch(/SECRET|foreign@example.test/)
        })
    }
}

test('обычная роль и одна роль сотрудника не получают ссылку или доступ через поддельный флаг', async ({
    context,
    page,
}) => {
    test.setTimeout(90_000)
    const labels = getMessages('en').management
    await context.addCookies([{ name: 'employee', value: 'true', url: baseURL }])
    await setSession(context, 'cabinet-employee-ordinary')

    for (const path of ['/en/organizer', '/en/organizer/events/cabinet-event/participants']) {
        await page.goto(`${path}?employee=true`)
        await expect(
            page.getByRole('main').getByText('Management event', { exact: true }),
        ).toBeVisible()
        await expect(page.getByRole('link', { name: labels.occupancySummary })).toHaveCount(0)
    }

    for (const token of ['cabinet-employee-ordinary', 'cabinet-employee-only']) {
        await setSession(context, token)
        await page.goto('/en/management/events/cabinet-event/occupancy-summary?employee=true')
        await expect(page.getByRole('main').getByRole('alert')).toHaveText(labels.summaryForbidden)
        await expect(page.getByRole('main').locator('dl')).toHaveCount(0)
    }
})

test('401 защищённого SDK после проверки сессии требует нового входа', async ({
    context,
    page,
}) => {
    await setSession(context)
    const path = '/en/management/events/preview-expired/occupancy-summary'
    await page.goto(path)
    await expect(page).toHaveURL(/\/en\/auth\?/)
    expect(new URL(page.url()).searchParams.get('returnTo')).toBe(path)
    await expect(page.getByRole('textbox', { name: getMessages('en').auth.email })).toBeVisible()
})

test('возврат на вкладку перечитывает сводку без кнопки обновления и сохраняет событие при смене языка', async ({
    context,
    page,
}) => {
    await setSession(context)
    const labels = getMessages('en')
    const path = '/en/management/events/preview-conflict/occupancy-summary'
    await page.goto(path)
    await expect(
        page.getByRole('button', { name: labels.shell.accountMenu, exact: true }),
    ).toBeEnabled()
    const summary = page.getByRole('region', { name: labels.management.occupancySummary })
    await expect(summary).toBeVisible()
    await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
    const initialDocument = await page.evaluate(() => performance.timeOrigin)
    const endpoint = '/api/participant/management-events/preview-conflict/occupancy-summary'
    const returned = page.waitForResponse(
        (response) => {
            const { pathname } = new URL(response.url())
            return (
                pathname === endpoint ||
                (pathname === path && response.request().headers().rsc === '1')
            )
        },
        { timeout: 30_000 },
    )
    const protocol = await context.newCDPSession(page)
    // Playwright удерживает фокус вкладки; отключаем эмуляцию для настоящих blur/focus.
    await protocol.send('Emulation.setFocusEmulationEnabled', { enabled: false })
    const { windowId } = await protocol.send('Browser.getWindowForTarget')
    await protocol.send('Browser.setWindowBounds', {
        windowId,
        bounds: { windowState: 'minimized' },
    })
    await protocol.send('Browser.setWindowBounds', { windowId, bounds: { windowState: 'normal' } })
    await protocol.send('Emulation.setFocusEmulationEnabled', { enabled: true })
    await protocol.detach()
    const restoredResponse = await returned
    expect(restoredResponse.status()).toBe(200)
    await expect(summary).toBeVisible()
    await expect(page.getByRole('main').getByRole('button')).toHaveCount(0)
    expect(await page.evaluate(() => performance.timeOrigin)).toBe(initialDocument)
    await page.getByRole('button', { name: 'RU, Русский', exact: true }).click()
    await expect(page).toHaveURL(path.replace('/en/', '/ru/'))
    await expect(
        page.getByRole('region', { name: getMessages('ru').management.occupancySummary }),
    ).toBeVisible()
})

test('ошибка сводки допускает повтор с клавиатуры и убирает кнопку после успеха', async ({
    context,
    page,
}) => {
    await setSession(context)
    const labels = getMessages('en').management
    await page.goto('/en/management/events/preview-error/occupancy-summary')
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(labels.summaryFailed)
    const retry = page.getByRole('button', { name: labels.retry, exact: true })
    await expect(retry).toBeEnabled()
    const endpoint = '/api/participant/management-events/preview-error/occupancy-summary'
    const snapshot = {
        eventId: 'preview-error',
        capacity: 10,
        confirmedSeats: 1,
        heldSeats: 0,
        occupiedSeats: 1,
        availableSeats: 9,
        capacityConflict: false,
        calculatedAt: '2026-12-05T12:01:00Z',
    }
    await page.route(`**${endpoint}`, async (route) => route.fulfill({ json: snapshot }))
    await retry.focus()
    const recovered = page.waitForResponse(
        (response) => new URL(response.url()).pathname === endpoint,
        { timeout: 30_000 },
    )
    await page.keyboard.press('Enter')
    const response = await recovered
    expect(response.status()).toBe(200)
    expect(zEmployeeOccupancySummary.parse(await response.json())).toEqual(snapshot)
    const summary = page.getByRole('region', { name: labels.occupancySummary })
    await expect(summary).toBeVisible()
    await expect(summary.locator('time')).toHaveAttribute('datetime', snapshot.calculatedAt)
    await expect(retry).toHaveCount(0)
    await expect(page.getByRole('main').getByRole('alert')).toHaveCount(0)
})

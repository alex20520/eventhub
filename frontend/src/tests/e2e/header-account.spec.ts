import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import {
    participantAccessDisabledKey,
    participantOperationContextKey,
} from '#/modules/participant-session/operation-context'

// Запросы проходят через Next handlers и SDK к backend-фикстуре, без подмены выхода.
test.use({ baseURL: 'http://localhost:3101' })

const sessionCookie = 'eventhub-participant-session'
const registrationId = '019b1000-0000-7000-8000-000000000003'

test.describe('аккаунт в шапке', () => {
    for (const locale of ['ru', 'en'] as const) {
        const labels = getMessages(locale)
        const privateTitle = locale === 'ru' ? 'Событие кабинета' : 'Cabinet event'

        test(`показывает гостю вход, обновляется после входа и управляется с клавиатуры: ${locale}`, async ({
            page,
        }) => {
            await page.goto(`/${locale}`)
            const header = page.getByRole('banner')
            const login = header.getByRole('link', { name: labels.shell.signIn, exact: true })
            await expect(login).toHaveAttribute('href', `/${locale}/auth`)
            await expect(
                header.getByRole('button', { name: labels.shell.accountMenu }),
            ).toHaveCount(0)
            await expect(
                header.getByRole('link', { name: labels.shell.myEvents, exact: true }).first(),
            ).toHaveAttribute('href', `/${locale}/cabinet`)
            await login.click()
            await expect(page).toHaveURL(`/${locale}/auth`)
            await page.getByRole('button', { name: labels.auth.sendCode }).click()
            await expect(page.getByRole('main').getByRole('alert')).toHaveText(
                labels.auth.emailRequired,
            )
            await page
                .getByRole('textbox', { name: labels.auth.email })
                .fill('cabinet@example.test')
            await page.getByRole('button', { name: labels.auth.sendCode }).click()
            await page.getByRole('textbox', { name: labels.auth.code }).fill('012345')
            await page.getByRole('button', { name: labels.auth.verifyCode }).click()
            await expect(page).toHaveURL(`/${locale}`, { timeout: 15_000 })

            const account = header.getByRole('button', { name: labels.shell.accountMenu })
            const menu = page.getByRole('menu', { name: labels.shell.accountMenu })
            await expect(login).toHaveCount(0)
            await expect(account).toHaveAttribute('aria-haspopup', 'menu')
            await account.focus()
            await account.press('ArrowDown')
            await expect(menu).toBeVisible()
            await expect(page.getByRole('menuitem', { name: labels.auth.signOut })).toBeFocused()
            await page.keyboard.press('Escape')
            await expect(menu).toHaveCount(0)
            await expect(account).toBeFocused()
            await account.press('Enter')
            await expect(menu).toBeVisible()
            await page.keyboard.press('Tab')
            await expect(menu).toHaveCount(0)
            await account.click()
            await expect(menu).toBeVisible()
            await page.getByRole('main').click({ position: { x: 10, y: 10 } })
            await expect(menu).toHaveCount(0)
            await account.click()
            await expect(menu).toBeVisible()
            await account.click()
            await expect(menu).toHaveCount(0)

            await header
                .getByRole('link', { name: labels.shell.myEvents, exact: true })
                .first()
                .click()
            await expect(page).toHaveURL(`/${locale}/cabinet`)
            await expect(header.locator('nav a[aria-current="location"]')).toHaveText([
                labels.shell.myEvents,
                labels.shell.myEvents,
            ])
            await expect(account).toBeVisible()
        })

        for (const [token, confirmed] of [
            ['cabinet-owner', true],
            ['cabinet-revoke-expired', true],
            ['cabinet-revoke-error', false],
        ] as const) {
            test(`выходит через настоящее действие шапки и скрывает приватные данные (${token}): ${locale}`, async ({
                context,
                page,
            }) => {
                await context.addCookies([
                    {
                        name: sessionCookie,
                        value: token,
                        url: 'http://localhost:3101',
                        httpOnly: true,
                        sameSite: 'Lax',
                    },
                ])
                const target = `/${locale}/cabinet/registrations/${registrationId}`
                await page.goto(target)
                const main = page.getByRole('main')
                await expect(main.getByText(privateTitle, { exact: true })).toBeVisible()
                await page.evaluate((key) => {
                    sessionStorage.setItem(
                        key,
                        JSON.stringify({
                            ownerUserId: '019b1000-0000-7000-8000-000000000001',
                            pending: 'private draft',
                        }),
                    )
                }, participantOperationContextKey)

                const revoked = page.waitForResponse(
                    (response) =>
                        new URL(response.url()).pathname === '/api/participant/session' &&
                        response.request().method() === 'DELETE',
                )
                await page
                    .getByRole('banner')
                    .getByRole('button', { name: labels.shell.accountMenu })
                    .click()
                await page.getByRole('menuitem', { name: labels.auth.signOut }).click()
                const response = await revoked
                expect(response.status()).toBe(confirmed ? 204 : 502)
                expect(response.headers()['cache-control']).toBe('no-store')
                const status = confirmed ? 'signedOut' : 'revokeUnconfirmed'
                await expect(main.getByText(labels.auth[status], { exact: true })).toBeVisible()
                await expect(
                    page.getByRole('banner').getByRole('link', { name: labels.shell.signIn }),
                ).toHaveAttribute('href', `/${locale}/auth`)
                await expect(page.getByRole('menu')).toHaveCount(0)
                await expect(main).not.toContainText(privateTitle)
                await expect(main).not.toContainText('cabinet@example.test')
                const cookies = await context.cookies()
                expect(cookies.some(({ name }) => name === sessionCookie)).toBe(false)
                expect(
                    await page.evaluate(
                        (key) => sessionStorage.getItem(key),
                        participantOperationContextKey,
                    ),
                ).toBeNull()
                expect(
                    await page.evaluate(
                        (key) => sessionStorage.getItem(key),
                        participantAccessDisabledKey,
                    ),
                ).toBe(status)

                // Даже вновь появившаяся cookie не снимает запрет вкладки без нового входа.
                await context.addCookies([
                    {
                        name: sessionCookie,
                        value: 'cabinet-owner',
                        url: 'http://localhost:3101',
                        httpOnly: true,
                        sameSite: 'Lax',
                    },
                ])
                await page.reload()
                await expect(main.getByText(labels.auth[status], { exact: true })).toBeVisible()
                await expect(main).not.toContainText(privateTitle)
                await expect(main).not.toContainText('cabinet@example.test')
                await expect(
                    page.getByRole('banner').getByRole('link', { name: labels.shell.signIn }),
                ).toBeVisible()
                await page.goto(`/${locale}`)
                await page.goBack()
                await expect(main).not.toContainText(privateTitle)
                await expect(main).not.toContainText('cabinet@example.test')
            })
        }

        test(`оставляет вход и выход доступными на узком экране без наложений: ${locale}`, async ({
            context,
            page,
        }) => {
            await page.setViewportSize({ width: 320, height: 740 })
            await page.goto(`/${locale}`)
            const header = page.getByRole('banner')
            const login = header.getByRole('link', { name: labels.shell.signIn, exact: true })
            await expect(login).toHaveText(labels.shell.signIn)
            await expect(login).toHaveAttribute('href', `/${locale}/auth`)

            for (const width of [320, 375, 420, 421]) {
                await page.setViewportSize({ width, height: 740 })
                const controls = [
                    header.getByRole('link', { name: 'EventHub', exact: true }),
                    header.getByRole('group', { name: labels.shell.language }),
                    header.getByRole('button', { name: labels.shell.themeToDark }),
                    login,
                    header.getByLabel(labels.shell.menu, { exact: true }),
                ]
                let previousRight = 0

                for (const control of controls) {
                    await expect(control).toBeVisible()
                    const box = await control.boundingBox()
                    expect(box).not.toBeNull()
                    expect(box?.x).toBeGreaterThanOrEqual(previousRight)
                    previousRight = (box?.x ?? 0) + (box?.width ?? 0)
                    expect(previousRight).toBeLessThanOrEqual(width)
                }

                expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(width)
            }

            await page.setViewportSize({ width: 320, height: 740 })
            await context.addCookies([
                {
                    name: sessionCookie,
                    value: 'cabinet-owner',
                    url: 'http://localhost:3101',
                    httpOnly: true,
                    sameSite: 'Lax',
                },
            ])
            // Предыдущий гостевой GET намеренно блокирует доступ до свежей проверки кода.
            await page.evaluate(() => sessionStorage.clear())
            await page.reload()
            const account = header.getByRole('button', { name: labels.shell.accountMenu })
            await expect(account).toBeVisible()
            await account.click()
            const menu = page.getByRole('menu', { name: labels.shell.accountMenu })
            await expect(menu).toBeVisible()
            const box = await menu.boundingBox()
            expect(box?.x).toBeGreaterThanOrEqual(0)
            expect((box?.x ?? 0) + (box?.width ?? 0)).toBeLessThanOrEqual(320)
            await page.getByRole('menuitem', { name: labels.auth.signOut }).click()
            await expect(login).toBeVisible()
            await expect(login).toBeFocused()
            await expect(menu).toHaveCount(0)
            await expect(page.getByText(labels.auth.signedOut, { exact: true })).toBeVisible()
        })
    }
})

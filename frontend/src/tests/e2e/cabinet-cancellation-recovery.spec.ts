import type { BrowserContext, Page } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { randomUUID } from 'node:crypto'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import { cancellationOperationContextKey } from '#/modules/participant-session/operation-context'

test.use({ baseURL: 'http://localhost:3101' })

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const readPath = `/api/participant/registrations/${registrationId}`
const detailReadPath = `/api/participant/event-registrations/${groupId}`
const now = '2099-12-10T11:50:00Z'
const cancelledAt = '2099-12-10T11:45:00Z'
const startsAt = '2099-12-10T12:00:00Z'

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

async function savedContext(page: Page) {
    return page.evaluate((key) => sessionStorage.getItem(key), cancellationOperationContextKey)
}

async function prepare(
    page: Page,
    context: BrowserContext,
    locale: Locale,
    mode: 'accept' | 'expire' | 'settled' = 'expire',
) {
    const id = randomUUID()
    const initialToken = `cabinet-recovery-${mode === 'accept' ? 'accept' : 'expire'}-${id}`
    const returnToken = `cabinet-recovery-return-${mode}-${id}`
    const otherOwnerToken = `cabinet-recovery-owner-b-${id}`
    await setSession(context, initialToken)
    await page.clock.setFixedTime(new Date('2099-12-10T11:44:00Z'))
    const labels = getMessages(locale)
    let registrationReads = 0
    page.on('response', (response) => {
        if (new URL(response.url()).pathname === readPath && response.ok()) {
            registrationReads += 1
        }
    })

    async function commands() {
        const journal = await Promise.all(
            [initialToken, returnToken, otherOwnerToken].map(async (token) => {
                const response = await page.request.get(
                    `http://127.0.0.1:4101/fixtures/cancellation-commands/${token}`,
                )
                expect(response.ok()).toBe(true)
                return (await response.json()) as { body: string; key: string; status: number }[]
            }),
        )
        return journal.flat()
    }

    const sessionReady = page.waitForResponse(
        (sessionResponse) =>
            new URL(sessionResponse.url()).pathname === '/api/participant/session' &&
            sessionResponse.status() === 200,
    )
    await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
    await sessionReady

    await expect(page.getByRole('main').getByText('cabinet@example.test')).toBeVisible()
    const dialog = page.getByRole('dialog')
    await openDialog(page, labels.cabinet.cancellationPreview.open, /Cabinet participant/)

    return {
        commands,
        dialog,
        labels,
        registrationReads: () => registrationReads,
        email: `${returnToken}@example.test`,
        otherOwnerToken,
    }
}

async function openDialog(page: Page, button: string, text: RegExp | string) {
    const dialog = page.getByRole('dialog')
    // На холодной dev-сборке Next может перемонтировать карточку после чтения.
    await expect(async () => {
        if (!(await dialog.isVisible())) {
            await page.getByRole('button', { name: button }).click()
        }

        await expect(dialog.getByText(text)).toBeVisible({ timeout: 1500 })
    }).toPass({ timeout: 10_000 })
}

async function confirmAndExpire(page: Page, scenario: Awaited<ReturnType<typeof prepare>>) {
    await scenario.dialog
        .getByRole('button', { name: scenario.labels.cabinet.cancellationPreview.confirm })
        .click()
    await page.clock.setFixedTime(new Date(now))
    await expect(
        page.getByRole('main').getByText(scenario.labels.auth.sessionExpired),
    ).toBeVisible()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.getByRole('main').getByText('cabinet@example.test')).toHaveCount(0)
    const pending = await savedContext(page)
    const commands = await scenario.commands()
    expect(commands).toEqual([
        { body: '', key: expect.stringMatching(/^[a-z0-9-]+$/i), status: 401 },
    ])
    expect(pending).not.toBeNull()
    expect(JSON.parse(pending!)).toEqual({
        ownerUserId,
        cancellations: [
            {
                registrationId,
                key: commands[0]!.key,
                pending: true,
                retryAt: null,
            },
        ],
    })
    return pending
}

async function signIn(page: Page, locale: Locale, email: string) {
    const labels = getMessages(locale).auth
    await page.getByRole('main').getByRole('link', { name: labels.eyebrow }).click()
    await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
    expect(new URL(page.url()).searchParams.get('returnTo')).toBe(
        `/${locale}/cabinet/event-registrations/${groupId}`,
    )
    await page.getByRole('textbox', { name: labels.email }).fill(email)
    await page.getByRole('button', { name: labels.sendCode }).click()
    await page.getByRole('textbox', { name: labels.code }).fill('012345')
    await page.getByRole('button', { name: labels.verifyCode }).click()
    await expect(page).toHaveURL(`/${locale}/cabinet/event-registrations/${groupId}`)
}

test.describe('восстановление отмены через общий вход', () => {
    test.describe.configure({ mode: 'default' })

    for (const locale of ['ru', 'en'] as const) {
        test(`${locale}: обычная отмена сохраняет серверный снимок одним POST без последующего повтора`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale, 'accept')
            await scenario.dialog
                .getByRole('button', { name: scenario.labels.cabinet.cancellationPreview.confirm })
                .click()
            const snapshot = page
                .getByRole('main')
                .getByRole('region', { name: scenario.labels.cabinet.cancellationSnapshot.title })
            await expect(snapshot.locator(`time[datetime="${cancelledAt}"]`)).toHaveCount(1)
            await expect(scenario.dialog).toHaveCount(0)
            await expect(
                page.getByRole('main').getByRole('button', {
                    name: scenario.labels.cabinet.place.refresh,
                    exact: true,
                }),
            ).toHaveCount(0)
            expect(await savedContext(page)).toBeNull()
            const refreshed = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname === detailReadPath &&
                    response.status() === 200,
            )
            await page.evaluate(() =>
                document.dispatchEvent(new Event('visibilitychange', { bubbles: true })),
            )
            await refreshed
            await expect(snapshot).toBeVisible()
            expect(await scenario.commands()).toEqual([
                { key: expect.stringMatching(/^[a-z0-9-]+$/i), status: 200, body: '' },
            ])
        })

        test(`${locale}: сохраняет исходную отмену после 401 и явно повторяет принятый replay после cutoff`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            const pending = await confirmAndExpire(page, scenario)
            const readsBeforeLogin = scenario.registrationReads()
            await signIn(page, locale, scenario.email)
            await expect.poll(scenario.registrationReads).toBeGreaterThan(readsBeforeLogin)
            expect(await scenario.commands()).toHaveLength(1)
            expect(await savedContext(page)).toBe(pending)
            const readsBeforeReload = scenario.registrationReads()
            await page.reload()
            await expect.poll(scenario.registrationReads).toBeGreaterThan(readsBeforeReload)
            await page
                .getByRole('button', { name: scenario.labels.cabinet.cancellationResult.open })
                .click()
            await expect(
                scenario.dialog.getByText(scenario.labels.cabinet.cancellationResult.unknown),
            ).toBeVisible()
            await expect(
                scenario.dialog.getByRole('button', {
                    name: scenario.labels.cabinet.cancellationResult.retryOperation,
                }),
            ).toBeEnabled()
            expect(await savedContext(page)).toBe(pending)
            expect(await scenario.commands()).toHaveLength(1)
            expect(Date.parse(cancelledAt)).toBeLessThan(Date.parse(now))

            const readsBeforeRefresh = scenario.registrationReads()
            await scenario.dialog
                .getByRole('button', { name: scenario.labels.cabinet.retryRead })
                .click()
            await expect.poll(scenario.registrationReads).toBeGreaterThan(readsBeforeRefresh)
            expect(await scenario.commands()).toHaveLength(1)
            await openDialog(
                page,
                scenario.labels.cabinet.cancellationResult.open,
                scenario.labels.cabinet.cancellationResult.unknown,
            )
            await scenario.dialog
                .getByRole('button', {
                    name: scenario.labels.cabinet.cancellationResult.retryOperation,
                })
                .click()
            await expect(
                page.getByRole('status', {
                    name: scenario.labels.cabinet.cancellationResult.announcement,
                }),
            ).toHaveText(scenario.labels.cabinet.cancellationResult.accepted)
            await expect(scenario.dialog).toHaveCount(0)
            const snapshot = page.getByRole('main').getByRole('region', {
                name: scenario.labels.cabinet.cancellationSnapshot.title,
            })
            await expect(snapshot.locator(`time[datetime="${cancelledAt}"]`)).toHaveCount(1)
            await expect(snapshot.locator(`time[datetime="${startsAt}"]`)).toHaveCount(1)
            await expect(
                snapshot.getByText(
                    scenario.labels.cabinet.cancellationSnapshot.windows.less_than_24h,
                ),
            ).toBeVisible()
            expect(await savedContext(page)).toBeNull()
            const refreshed = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname === detailReadPath &&
                    response.status() === 200,
            )
            await page.evaluate(() =>
                document.dispatchEvent(new Event('visibilitychange', { bubbles: true })),
            )
            await refreshed
            await expect(snapshot).toBeVisible()
            const commands = await scenario.commands()
            expect(commands).toEqual([
                { key: expect.stringMatching(/^[a-z0-9-]+$/i), status: 401, body: '' },
                { key: commands[0]!.key, status: 200, body: '' },
            ])
        })

        test(`${locale}: удаляет контекст A при входе B без повтора отмены`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            await confirmAndExpire(page, scenario)
            await signIn(page, locale, `${scenario.otherOwnerToken}@example.test`)
            await expect(
                page.getByRole('main').getByText('Cabinet event B', { exact: true }),
            ).toBeVisible()
            expect(await savedContext(page)).toBeNull()
            await expect(
                page.getByRole('button', { name: scenario.labels.cabinet.cancellationResult.open }),
            ).toHaveCount(0)
            await page.reload()
            await expect(
                page.getByRole('main').getByText('Cabinet event B', { exact: true }),
            ).toBeVisible()
            expect(await savedContext(page)).toBeNull()
            expect(await scenario.commands()).toHaveLength(1)
        })

        test(`${locale}: останавливает повтор A при смене cookie на B и сохраняет действующий вход B`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            await confirmAndExpire(page, scenario)
            await signIn(page, locale, scenario.email)
            await page
                .getByRole('button', { name: scenario.labels.cabinet.cancellationResult.open })
                .click()
            const retry = scenario.dialog.getByRole('button', {
                name: scenario.labels.cabinet.cancellationResult.retryOperation,
            })
            await expect(retry).toBeEnabled()
            await setSession(context, scenario.otherOwnerToken)
            await retry.click()
            await expect(
                page.getByRole('main').getByText('Cabinet event B', { exact: true }),
            ).toBeVisible()
            expect(await savedContext(page)).toBeNull()
            expect(await scenario.commands()).toHaveLength(1)
            const cookies = await context.cookies()
            expect(
                cookies.find((cookie) => cookie.name === 'eventhub-participant-session')?.value,
            ).toBe(scenario.otherOwnerToken)
        })

        test(`${locale}: завершает восстановление по GET отменённого места после входа без новой команды`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale, 'settled')
            await confirmAndExpire(page, scenario)
            const readsBeforeLogin = scenario.registrationReads()
            await signIn(page, locale, scenario.email)
            await expect.poll(scenario.registrationReads).toBeGreaterThan(readsBeforeLogin)
            await expect(
                page.getByRole('status', {
                    name: scenario.labels.cabinet.cancellationResult.announcement,
                }),
            ).toHaveText(scenario.labels.cabinet.cancellationResult.accepted)
            await expect(scenario.dialog).toHaveCount(0)
            await expect(
                page.getByRole('main').locator(`time[datetime="${cancelledAt}"]`),
            ).toHaveCount(1)
            await expect.poll(async () => savedContext(page)).toBeNull()
            await expect(
                page.getByRole('button', {
                    name: scenario.labels.cabinet.cancellationResult.retryOperation,
                }),
            ).toHaveCount(0)
            expect(await scenario.commands()).toHaveLength(1)
        })
    }
})

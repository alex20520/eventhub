import type { BrowserContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import { participantOperationContextKey } from '#/modules/participant-session/operation-context'

const baseURL = process.env.CATALOG_TEST_URL ?? 'http://localhost:3101'
test.use({ baseURL })

declare global {
    interface Window {
        cabinetBackProbe?: { leaked: boolean; frames: number }
    }
}

const labels = getMessages('en').auth
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const paths = ['/en/cabinet', `/en/cabinet/event-registrations/${groupId}`] as const
const pending = {
    ownerUserId,
    registrationId,
    key: '019b1000-0000-4000-8000-000000000005',
    status: 'pending',
}

async function setSession(context: BrowserContext, token = 'cabinet-owner') {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: token,
            url: baseURL,
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
}

async function savePending(page: Page) {
    await page.evaluate(
        ({ context, key }) => sessionStorage.setItem(key, JSON.stringify(context)),
        { context: pending, key: participantOperationContextKey },
    )
}

function title(page: Page, text = 'Cabinet event') {
    return page.getByRole('main').getByText(text, { exact: true })
}

async function restoreFromCache(page: Page) {
    const oldDataWasRemoved = await page.evaluate(() => {
        dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))
        const hidden = !document.querySelector('main')?.textContent?.includes('Cabinet event')
        dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))
        return hidden
    })
    expect(oldDataWasRemoved).toBe(true)
}

test.describe('изоляция сессии кабинета', () => {
    // Параллельная компиляция маршрутов в Next dev перезагружает документ посреди ввода кода.
    test.describe.configure({ mode: 'default' })

    for (const path of paths) {
        test(`восстановление bfcache скрывает A до свежего чтения B: ${path}`, async ({
            context,
            page,
        }) => {
            await setSession(context)
            await page.goto(path)
            await expect(title(page)).toBeVisible()
            await savePending(page)
            await setSession(context, 'cabinet-owner-b')

            let release: () => void = () => undefined
            const hold = new Promise<void>((resolve) => {
                release = resolve
            })
            await page.route('**/en/cabinet**', async (route) => {
                if (route.request().headers().rsc === '1') {
                    await hold
                }

                await route.continue()
            })
            await restoreFromCache(page)
            await expect(title(page)).toHaveCount(0)
            await expect(title(page, 'Cabinet event B')).toHaveCount(0)
            release()
            await expect(title(page, 'Cabinet event B')).toBeVisible()
            await expect(title(page)).toHaveCount(0)
            expect(
                await page.evaluate(
                    (key) => sessionStorage.getItem(key),
                    participantOperationContextKey,
                ),
            ).toBeNull()
        })
    }

    test('при устойчивом расхождении владельцев кабинет обновляется автоматически один раз', async ({
        context,
        page,
    }) => {
        await setSession(context)
        let mismatchSession = true
        await page.route('**/api/participant/session', async (route) => {
            if (!mismatchSession) {
                await route.continue()
                return
            }

            await route.fulfill({
                json: {
                    user: {
                        id: '019b1000-0000-7000-8000-000000000002',
                        email: 'cabinet-b@example.test',
                    },
                },
            })
        })
        let refreshes = 0
        page.on('request', (request) => {
            if (request.headers().rsc === '1' && new URL(request.url()).pathname === paths[0]) {
                refreshes += 1
            }
        })

        await page.goto(paths[0])
        await expect.poll(() => refreshes).toBe(1)
        await page.waitForLoadState('networkidle')
        await expect(page.getByRole('main').getByText(labels.sessionChanged)).toBeVisible()
        await expect(title(page)).toHaveCount(0)
        expect(refreshes).toBe(1)

        let navigations = 0
        page.on('request', (request) => {
            if (!request.isNavigationRequest() || new URL(request.url()).pathname !== paths[0]) {
                return
            }

            mismatchSession = false
            navigations += 1
        })
        await page.getByRole('main').getByRole('button', { name: labels.refreshSession }).click()
        await expect(title(page)).toBeVisible()
        expect(navigations).toBe(1)
    })

    test('поздний серверный GET после общего выхода не возвращает данные и контекст', async ({
        context,
        page,
    }) => {
        await setSession(context)
        await page.goto('/en/cabinet')
        await expect(title(page)).toBeVisible()
        await savePending(page)

        let release: () => void = () => undefined
        let captured: () => void = () => undefined
        const hold = new Promise<void>((resolve) => {
            release = resolve
        })
        const responseReady = new Promise<void>((resolve) => {
            captured = resolve
        })
        await page.route(`**/en/cabinet/event-registrations/${groupId}**`, async (route) => {
            const response = await route.fetch()
            captured()
            await hold
            await route.fulfill({ response })
        })
        await page
            .getByRole('main')
            .getByRole('link', { name: getMessages('en').cabinet.paymentsAndRefunds, exact: true })
            .click()
        await responseReady
        await page.getByRole('button', { name: getMessages('en').shell.accountMenu }).click()
        await page.getByRole('menuitem', { name: labels.signOut }).click()
        await expect(
            page.getByRole('main').getByRole('status').filter({ hasText: labels.signedOut }),
        ).toBeVisible()
        release()
        await expect(page).toHaveURL(`/en/cabinet/event-registrations/${groupId}`)
        await expect(
            page.getByRole('main').getByRole('status').filter({ hasText: labels.signedOut }),
        ).toBeVisible()
        await expect(title(page)).toHaveCount(0)
        expect(
            await page.evaluate(
                (key) => sessionStorage.getItem(key),
                participantOperationContextKey,
            ),
        ).toBeNull()
    })

    for (const sameOwner of [true, false]) {
        test(`401 сохраняет минимальный контекст, вход ${sameOwner ? 'A сохраняет' : 'B удаляет'} его без POST отмены`, async ({
            context,
            page,
        }) => {
            const mutations: string[] = []
            page.on('request', (request) => {
                if (
                    new URL(request.url()).pathname.startsWith('/api/participant/') &&
                    request.method() !== 'GET'
                ) {
                    mutations.push(`${request.method()} ${new URL(request.url()).pathname}`)
                }
            })
            await setSession(context)
            await page.goto('/en/cabinet')
            await expect(title(page)).toBeVisible()
            await savePending(page)
            await page.route('**/api/participant/session', async (route) =>
                route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
            )
            await restoreFromCache(page)
            await expect(page.getByRole('main').getByText(labels.sessionExpired)).toBeVisible()
            await expect(title(page)).toHaveCount(0)
            expect(
                await page.evaluate(
                    (key) => sessionStorage.getItem(key),
                    participantOperationContextKey,
                ),
            ).toBe(JSON.stringify(pending))

            await page.unroute('**/api/participant/session')
            await page.getByRole('main').getByRole('link', { name: labels.eyebrow }).click()
            await page
                .getByRole('textbox', { name: labels.email })
                .fill(sameOwner ? 'cabinet@example.test' : 'cabinet-b@example.test')
            const emailCodeResponse = page.waitForResponse('**/api/participant/email-codes')
            await page.getByRole('button', { name: labels.sendCode }).click()
            const response = await emailCodeResponse
            expect(response.status()).toBe(202)
            await page.getByRole('textbox', { name: labels.code }).fill('012345')
            await page.getByRole('button', { name: labels.verifyCode }).click()
            await expect(title(page, sameOwner ? 'Cabinet event' : 'Cabinet event B')).toBeVisible()
            expect(
                await page.evaluate(
                    (key) => sessionStorage.getItem(key),
                    participantOperationContextKey,
                ),
            ).toBe(sameOwner ? JSON.stringify(pending) : null)
            expect(mutations).toEqual([
                'POST /api/participant/email-codes',
                'POST /api/participant/sessions',
            ])
        })
    }

    test('возврат из истории и новая вкладка не переиспользуют данные A', async ({
        context,
        page,
    }) => {
        await setSession(context)
        await page.goto('/en/cabinet')
        await expect(title(page)).toBeVisible()
        await page
            .getByRole('banner')
            .getByRole('link', { name: getMessages('en').shell.catalog, exact: true })
            .filter({ visible: true })
            .click()
        await expect(page).toHaveURL('/en')
        await setSession(context, 'cabinet-owner-b')
        let release!: () => void
        const hold = new Promise<void>((resolve) => {
            release = resolve
        })
        await page.route('**/api/participant/session', async (route) => {
            await hold
            await route.continue()
        })
        await page.evaluate(() => {
            const probe = { leaked: false, frames: 0 }
            window.cabinetBackProbe = probe
            function inspect() {
                if (location.pathname === '/en/cabinet') {
                    probe.frames++
                    if (document.querySelector('main')?.innerText.includes('Cabinet event')) {
                        probe.leaked = true
                    }
                }
                requestAnimationFrame(inspect)
            }
            requestAnimationFrame(inspect)
        })
        try {
            await page.goBack({ waitUntil: 'commit' })
            await expect
                .poll(() => page.evaluate(() => window.cabinetBackProbe?.frames ?? 0))
                .toBeGreaterThan(5)
            expect(await page.evaluate(() => window.cabinetBackProbe?.leaked)).toBe(false)
        } finally {
            release()
        }
        await expect(title(page, 'Cabinet event B')).toBeVisible()
        await expect(title(page)).toHaveCount(0)

        const restored = await context.newPage()
        await restored.goto('/en/cabinet')
        await expect(title(restored, 'Cabinet event B')).toBeVisible()
        await expect(title(restored)).toHaveCount(0)
        await restored.close()
    })

    test('возврат фокуса перечитывает ресурс даже при том же ownerUserId', async ({
        context,
        page,
    }) => {
        await setSession(context)
        await page.goto('/en/cabinet')
        await expect(title(page)).toBeVisible()
        let resourceReads = 0
        let release: () => void = () => undefined
        const hold = new Promise<void>((resolve) => {
            release = resolve
        })
        await page.route('**/api/participant/cabinet-events?**', async (route) => {
            resourceReads += 1
            await hold

            await route.continue()
        })
        await page.evaluate(() => dispatchEvent(new Event('focus')))
        await expect.poll(() => resourceReads).toBe(1)
        await expect(title(page)).toBeVisible()
        release()
        await expect(title(page)).toBeVisible()
    })
})

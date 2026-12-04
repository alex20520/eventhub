import type { BrowserContext, Page } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101' })

const groupId = '019b1000-0000-7000-8000-000000000004'
const paths = ['/cabinet?period=current', `/cabinet/event-registrations/${groupId}`]

async function setSession(context: BrowserContext, token = 'cabinet-owner') {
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

async function signIn(page: Page, locale: Locale) {
    const labels = getMessages(locale).auth
    await page.getByRole('button', { name: labels.sendCode }).click()
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(labels.emailRequired)
    await page.getByRole('textbox', { name: labels.email }).fill('cabinet@example.test')
    await page.getByRole('button', { name: labels.sendCode }).click()
    await page.getByRole('textbox', { name: labels.code }).fill('012345')
    await page.getByRole('button', { name: labels.verifyCode }).click()
}

async function expectNoindex(page: Page) {
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
}

test.describe('маршруты кабинета', () => {
    for (const locale of ['ru', 'en'] as const) {
        test(`старые frontend пути заявки и места возвращают 404: ${locale}`, async ({
            context,
            page,
        }) => {
            await setSession(context)

            for (const prefix of ['', `/${locale}`]) {
                for (const path of [
                    `/cabinet/registration-groups/${groupId}`,
                    `/cabinet/applications/${groupId}`,
                    `/cabinet/registrations/019b1000-0000-7000-8000-000000000003`,
                    `/registration-groups/${groupId}/checkout`,
                    `/registration-groups/${groupId}/result`,
                    `/applications/${groupId}/checkout`,
                    `/applications/${groupId}/result`,
                ]) {
                    const removed = await page.request.get(`${prefix}${path}?from=legacy`, {
                        maxRedirects: 0,
                    })
                    expect(removed.status(), `${prefix}${path}`).toBe(404)
                    expect(removed.headers().location).toBeUndefined()
                    expect(await removed.text()).not.toMatch(
                        /cabinet@example.test|Cabinet participant/,
                    )
                }
            }
        })
    }

    for (const locale of ['ru', 'en'] as const) {
        for (const resource of ['event-registrations']) {
            test(`вход не переносит email из ID в redirect или ссылку: ${locale}/${resource}`, async ({
                context,
                page,
            }) => {
                const email = 'mail.pii@example.test'
                const target = `/${locale}/cabinet/${resource}/${encodeURIComponent(email)}`
                const labels = getMessages(locale).auth
                const authURLs: string[] = []
                page.on('request', (request) => {
                    if (new URL(request.url()).pathname === `/${locale}/auth`) {
                        authURLs.push(request.url())
                    }
                })

                await page.goto(target)
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(`/${locale}`)
                await expect(page.getByRole('textbox', { name: labels.email })).toBeVisible()

                await page.evaluate(() => sessionStorage.clear())
                await setSession(context)
                await page.route('**/api/participant/session', async (route) =>
                    route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
                )
                await page.goto(target)
                const login = page.getByRole('main').getByRole('link', { name: labels.eyebrow })
                await expect(login).toHaveAttribute(
                    'href',
                    `/${locale}/auth?${new URLSearchParams({ returnTo: `/${locale}` })}`,
                )
                await login.click()
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(`/${locale}`)

                expect(authURLs.length).toBeGreaterThan(0)

                for (const authURL of authURLs) {
                    expect(authURL).not.toContain(email)
                    expect(authURL).not.toContain(encodeURIComponent(email))
                    expect(authURL).not.toContain(encodeURIComponent(encodeURIComponent(email)))
                    expect(new URL(authURL).searchParams.get('returnTo')).toBe(`/${locale}`)
                }
            })
        }
    }

    for (const path of paths) {
        test(`сервер прочитал A, клиент подтвердил B и перечитал без данных A: ${path}`, async ({
            context,
            page,
        }) => {
            const target = `/en${path}`
            const mutations: string[] = []
            let switched = false
            await setSession(context)
            await page.addInitScript(() => {
                Reflect.set(globalThis, 'cabinetOwnerAVisible', false)
                new MutationObserver(() => {
                    if (
                        [...document.querySelectorAll('main p, main a, main h1, main h2')].some(
                            (element) => element.textContent === 'Cabinet event',
                        )
                    ) {
                        Reflect.set(globalThis, 'cabinetOwnerAVisible', true)
                    }
                }).observe(document, { childList: true, subtree: true, characterData: true })
            })
            await page.route('**/api/participant/session', async (route) => {
                if (!switched) {
                    switched = true
                    await setSession(context, 'cabinet-owner-b')
                }

                await route.continue()
            })
            page.on('request', (request) => {
                if (
                    new URL(request.url()).pathname.startsWith('/api/participant/') &&
                    request.method() !== 'GET'
                ) {
                    mutations.push(request.method())
                }
            })
            const response = await page.goto(target)
            const serverHTML = await response?.text()
            expect(serverHTML).toContain('Cabinet event')
            expect(serverHTML).not.toContain('Cabinet event B')
            await expect(
                page.getByRole('main').getByText('Cabinet event B', { exact: true }),
            ).toBeVisible({ timeout: 15_000 })
            await expect(
                page.getByRole('main').getByText('Cabinet event', { exact: true }),
            ).toHaveCount(0)
            expect(
                await page.evaluate(() => Reflect.get(globalThis, 'cabinetOwnerAVisible') === true),
            ).toBe(false)
            expect(mutations).toEqual([])
            await expect(page).toHaveURL(target)
        })
    }

    test('404 различает контрактный отказ, повреждённый ответ и сбой backend на страницах', async ({
        context,
        page,
    }) => {
        test.setTimeout(60_000)
        const labels = getMessages('en').cabinet
        const routes = [
            { path: '/en/cabinet', details: false },
            { path: `/en/cabinet/event-registrations/${groupId}`, details: true },
        ]

        for (const token of [
            'cabinet-404-valid',
            'cabinet-404-malformed',
            'cabinet-404-invalid-json',
            'cabinet-404-unknown',
            'cabinet-404-wrong-resource',
        ]) {
            await setSession(context, token)

            for (const route of routes) {
                const unavailable = route.details && token === 'cabinet-404-valid'
                const response = await page.goto(route.path)
                const main = page.getByRole('main')

                await expect(
                    main.getByText(unavailable ? labels.unavailable : labels.failed, {
                        exact: true,
                    }),
                ).toBeVisible()
                await expect(
                    main.getByText(unavailable ? labels.failed : labels.unavailable, {
                        exact: true,
                    }),
                ).toHaveCount(0)
                expect(await response?.text()).not.toMatch(
                    /SECRET|foreign@example.test|unknown_backend_error/,
                )
            }
        }
    })

    for (const locale of ['ru', 'en'] as const) {
        const labels = getMessages(locale)
        const eventTitle = locale === 'ru' ? 'Событие кабинета' : 'Cabinet event'

        for (const path of paths) {
            const target = `/${locale}${path}`
            test(`прямой защищённый URL и noindex: ${target}`, async ({ context, page }) => {
                await setSession(context)
                const response = await page.goto(target)
                await expect(
                    page.getByRole('main').getByText(eventTitle, { exact: true }),
                ).toBeVisible()
                await expect(page).toHaveURL(target, { timeout: 15_000 })
                await expect(page.locator('html')).toHaveAttribute('lang', locale)
                const activeLinks = page.locator('header nav a[aria-current="location"]')
                await expect(activeLinks).toHaveText([labels.shell.myEvents])
                await page.getByRole('button', { name: labels.shell.accountMenu }).click()
                await expect(
                    page.getByRole('menuitem', { name: labels.auth.signOut }),
                ).toBeVisible()
                await page.keyboard.press('Escape')
                await expectNoindex(page)
                expect(response?.headers()['cache-control']).toContain('no-store')
                expect(await response?.text()).not.toContain('cabinet-owner')
                await expect(page).toHaveTitle(`${labels.cabinet.title} · EventHub`)
            })

            test(`общий вход возвращает по исходной ссылке: ${target}`, async ({ page }) => {
                const mutations: string[] = []
                page.on('request', (request) => {
                    if (request.method() !== 'GET') {
                        mutations.push(`${request.method()} ${new URL(request.url()).pathname}`)
                    }
                })
                const html = await page.request
                    .get(target)
                    .then(async (response) => response.text())
                await page.goto(target)
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
                await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible()
                await expectNoindex(page)
                expect(html).not.toContain(eventTitle)
                await signIn(page, locale)
                await expect(page).toHaveURL(target, { timeout: 15_000 })
                await expect(
                    page.getByRole('main').getByText(eventTitle, { exact: true }),
                ).toBeVisible()
                expect(mutations).toEqual([
                    'POST /api/participant/email-codes',
                    'POST /api/participant/sessions',
                ])
            })

            test(`401 личного GET требует нового входа даже при живом Identity: ${target}`, async ({
                context,
                page,
            }) => {
                await setSession(context, 'cabinet-read-expired')
                await page.goto(target)
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
                await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible()
                await expect(page.getByText(eventTitle, { exact: true })).toHaveCount(0)
                await signIn(page, locale)
                await expect(page).toHaveURL(target, { timeout: 15_000 })
                await expect(
                    page.getByRole('main').getByText(eventTitle, { exact: true }),
                ).toBeVisible()
            })
        }

        test(`чужой, неизвестный и невалидный ID неразличимы: ${locale}`, async ({
            context,
            page,
        }) => {
            await setSession(context)

            for (const resource of ['event-registrations']) {
                let previous: string | null | undefined

                for (const id of [
                    '019b1000-0000-7000-8000-000000000008',
                    '019b1000-0000-7000-8000-000000000009',
                    'invalid-id',
                ]) {
                    const response = await page.goto(`/${locale}/cabinet/${resource}/${id}`)
                    await expect(
                        page.getByText(labels.cabinet.unavailable, { exact: true }),
                    ).toBeVisible()
                    await expect(
                        page.getByRole('main').getByRole('link', { name: labels.cabinet.title }),
                    ).toHaveAttribute('href', `/${locale}/cabinet`)
                    await expectNoindex(page)
                    const content = await page.getByRole('main').textContent()

                    if (previous !== undefined) {
                        expect(content).toBe(previous)
                    }

                    previous = content
                    expect(await response?.text()).not.toMatch(
                        /SECRET|foreign@example.test|Cabinet participant/,
                    )
                }
            }
        })

        test(`клиентский 401 скрывает данные и предлагает общий вход с возвратом: ${locale}`, async ({
            context,
            page,
        }) => {
            const target = `/${locale}/cabinet/event-registrations/${groupId}`
            await setSession(context)
            await page.route('**/api/participant/session', async (route) =>
                route.fulfill({
                    status: 401,
                    json: { error: { code: 'unauthorized' } },
                }),
            )
            await page.goto(target)
            await expect(page.getByText(labels.auth.sessionExpired)).toBeVisible()
            await expect(page.getByRole('main').getByText(eventTitle, { exact: true })).toHaveCount(
                0,
            )
            const login = page.getByRole('main').getByRole('link', { name: labels.auth.eyebrow })
            await expect(login).toHaveAttribute(
                'href',
                `/${locale}/auth?${new URLSearchParams({ returnTo: target })}`,
            )
            await login.click()
            await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible()
            expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
        })

        test(`401 Identity и 5xx отличаются от отсутствующей записи: ${locale}`, async ({
            context,
            page,
        }) => {
            await setSession(context, 'cabinet-expired')
            await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
            await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
            await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible()

            await page.evaluate(() => sessionStorage.clear())
            await setSession(context, 'cabinet-read-error')
            await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
            await expect(page.getByRole('main').getByRole('alert')).toHaveText(
                labels.cabinet.failed,
            )
            await expect(page.getByText(labels.cabinet.unavailable, { exact: true })).toHaveCount(0)
            await expect(page.getByRole('textbox', { name: labels.auth.email })).toHaveCount(0)
        })
    }
})

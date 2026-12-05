import type { Page } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import {
    participantAccessDisabledKey,
    participantOperationContextKey,
} from '#/modules/participant-session/operation-context'

// Routing fixtures only: Identity responses are mocked at the same-origin
// boundary. Registration/checkout/result screens belong to later tasks.
test.use({ baseURL: 'http://localhost:3101' })

async function enterEmail(page: Page, locale: Locale) {
    const labels = getMessages(locale).auth
    // Wait for interactive validation before typing into the streamed form.
    await page.getByRole('button', { name: labels.sendCode }).click()
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(labels.emailRequired)
    await page.getByRole('textbox', { name: labels.email }).fill('person@example.com')
    await page.getByRole('textbox', { name: labels.email }).press('Enter')
}

async function mockIdentity(page: Page, rejectFirstCode = false) {
    const mutations: string[] = []
    let codeAttempts = 0
    let authenticated = false
    page.on('request', (request) => {
        if (request.method() === 'POST') {
            mutations.push(new URL(request.url()).pathname)
        }
    })
    await page.route('**/api/participant/**', async (route) => {
        const path = new URL(route.request().url()).pathname

        if (path === '/api/participant/email-codes') {
            await route.fulfill({ status: 202, body: '' })
        } else if (path === '/api/participant/sessions') {
            codeAttempts += 1
            authenticated = !rejectFirstCode || codeAttempts !== 1
            await route.fulfill({
                status: rejectFirstCode && codeAttempts === 1 ? 401 : 201,
                contentType: 'application/json',
                body: JSON.stringify({ authenticated: true }),
            })
        } else if (path === '/api/participant/session') {
            await route.fulfill({
                status: authenticated ? 200 : 401,
                contentType: 'application/json',
                body: JSON.stringify(
                    authenticated
                        ? { user: { id: 'participant-one' } }
                        : { error: { code: 'unauthorized' } },
                ),
            })
        } else {
            await route.abort()
        }
    })
    return mutations
}

test.describe('participant auth continuation', () => {
    for (const locale of ['ru', 'en'] as const) {
        for (const path of [
            '/events/catalog-one/registration',
            '/registration-groups/7ad4604a-0d82-4b27-bdb0-d5a0f72bc4fc/checkout',
            '/registration-groups/7ad4604a-0d82-4b27-bdb0-d5a0f72bc4fc/result',
        ]) {
            test(`возвращает к тому же ресурсу на ${locale}: ${path}`, async ({ page }) => {
                const labels = getMessages(locale).auth
                const target = `/${locale}${path}`
                const mutations = await mockIdentity(page)
                const auth = `/${locale}/auth?${new URLSearchParams({ returnTo: target })}`
                await page.goto(auth)
                await expect(page.locator('html')).toHaveAttribute('lang', locale)
                await enterEmail(page, locale)
                await expect(
                    page.getByRole('status').filter({ hasText: labels.accepted }),
                ).toHaveText(labels.accepted)
                await expect(page).toHaveURL(auth)
                await page.getByRole('textbox', { name: labels.code }).fill('012345')
                await page.getByRole('button', { name: labels.verifyCode }).click()
                await expect(page).toHaveURL(target, { timeout: 15_000 })
                const url = new URL(page.url())
                expect(url.search).toBe('')
                expect(url.hash).toBe('')
                expect(url.href).not.toMatch(/person|012345|email|token|success|participants/)
                expect(mutations).toEqual([
                    '/api/participant/email-codes',
                    '/api/participant/sessions',
                ])
            })
        }

        for (const target of [
            'https://evil.example/path',
            '//evil.example/path',
            '/cabinet/admin',
            '/en/events/%2e%2e/registration',
            '/en/events/one%2ftwo/registration',
            '/en/registration-groups/group-42/result?success=true&email=person@example.com&token=secret',
        ]) {
            test(`безопасная афиша на ${locale} для ${target}`, async ({ page }) => {
                const labels = getMessages(locale).auth
                const mutations = await mockIdentity(page)
                await page.goto(`/${locale}/auth?${new URLSearchParams({ returnTo: target })}`)
                await enterEmail(page, locale)
                await page.getByRole('textbox', { name: labels.code }).fill('012345')
                await page.getByRole('button', { name: labels.verifyCode }).click()
                await expect(page).toHaveURL(`/${locale}`, { timeout: 15_000 })
                expect(new URL(page.url()).origin).toBe('http://localhost:3101')
                expect(mutations).toEqual([
                    '/api/participant/email-codes',
                    '/api/participant/sessions',
                ])
            })
        }
    }

    test('параметры успеха и отклонённый код не запускают переход или отправку', async ({
        page,
    }) => {
        const labels = getMessages('en').auth
        const target = '/en/events/catalog-one/registration'
        const mutations = await mockIdentity(page, true)
        const auth = `/en/auth?${new URLSearchParams({ returnTo: target, success: 'true', authenticated: 'true' })}`
        await page.goto(auth)
        await expect(page.getByRole('textbox', { name: labels.email })).toBeVisible()
        await expect(page).toHaveURL(auth)
        expect(mutations).toEqual([])
        await enterEmail(page, 'en')
        await page.getByRole('textbox', { name: labels.code }).fill('012345')
        await page.getByRole('button', { name: labels.verifyCode }).click()
        await expect(page.getByRole('main').getByRole('alert')).toHaveText(labels.verificationError)
        await expect(page).toHaveURL(auth)
        await page.getByRole('button', { name: labels.verifyCode }).click()
        await expect(page).toHaveURL(target, { timeout: 15_000 })
        expect(mutations).toEqual([
            '/api/participant/email-codes',
            '/api/participant/sessions',
            '/api/participant/sessions',
        ])
    })
})

const sessionCookie = 'eventhub-participant-session'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'

async function mockSessionLifecycle(
    page: Page,
    {
        expired = false,
        nextOwner = ownerUserId,
        revokeStatus = 204,
    }: { expired?: boolean; nextOwner?: string; revokeStatus?: number } = {},
) {
    let authenticated = !expired
    const requests: string[] = []
    await page.route('**/api/participant/**', async (route) => {
        const request = route.request()
        const path = new URL(request.url()).pathname
        requests.push(`${request.method()} ${path}`)

        if (path === '/api/participant/email-codes') {
            await route.fulfill({ status: 202, body: '' })
        } else if (path === '/api/participant/sessions') {
            authenticated = true
            await route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify({ authenticated: true }),
            })
        } else if (path === '/api/participant/session' && request.method() === 'DELETE') {
            authenticated = false
            await route.fulfill({
                status: revokeStatus,
                headers: {
                    'Set-Cookie': `${sessionCookie}=; Path=/; HttpOnly; SameSite=Lax; Max-Age=0`,
                },
                body: '',
            })
        } else if (path === '/api/participant/session') {
            await route.fulfill({
                status: authenticated ? 200 : 401,
                contentType: 'application/json',
                body: JSON.stringify(
                    authenticated
                        ? { user: { id: nextOwner } }
                        : { error: { code: 'unauthorized' } },
                ),
            })
        } else {
            await route.abort()
        }
    })
    return requests
}

test.describe('participant session expiry and logout', () => {
    for (const locale of ['ru', 'en'] as const) {
        test(`401 keeps the cookie and requires a fresh same-user login without submission: ${locale}`, async ({
            context,
            page,
        }) => {
            const labels = getMessages(locale).auth
            const target = `/${locale}/events/catalog-one/registration`
            const requests = await mockSessionLifecycle(page, { expired: true })
            await context.addCookies([
                {
                    name: sessionCookie,
                    value: 'expired-test-credential',
                    url: 'http://localhost:3101',
                    httpOnly: true,
                    sameSite: 'Lax',
                },
            ])
            await page.goto(`/${locale}/auth?${new URLSearchParams({ returnTo: target })}`)
            await expect(page.getByText(labels.sessionExpired)).toBeVisible()
            const cookies = await context.cookies()
            expect(cookies.find((cookie) => cookie.name === sessionCookie)?.value).toBe(
                'expired-test-credential',
            )
            await page.evaluate(
                ({ key, owner }) => {
                    sessionStorage.setItem(
                        key,
                        JSON.stringify({ ownerUserId: owner, pending: 'opaque-context' }),
                    )
                },
                { key: participantOperationContextKey, owner: ownerUserId },
            )
            // Next development Strict Mode may repeat the initial read. Only
            // reads are allowed before explicit login; no operation is replayed.
            const initialReads = [...requests]
            expect(initialReads.length).toBeGreaterThan(0)
            expect(
                initialReads.every((request) => request === 'GET /api/participant/session'),
            ).toBe(true)
            await enterEmail(page, locale)
            await page.getByRole('textbox', { name: labels.code }).fill('012345')
            await page.getByRole('button', { name: labels.verifyCode }).click()
            await expect(page).toHaveURL(target, { timeout: 15_000 })
            expect(
                await page.evaluate(
                    (key) => JSON.parse(sessionStorage.getItem(key) ?? 'null'),
                    participantOperationContextKey,
                ),
            ).toEqual({ ownerUserId, pending: 'opaque-context' })
            expect(requests).toEqual([
                ...initialReads,
                'POST /api/participant/email-codes',
                'POST /api/participant/sessions',
                'GET /api/participant/session',
            ])
        })

        for (const revokeStatus of [204, 401, 502] as const) {
            test(`logout ${revokeStatus} removes cookie/context and gives an accurate localized status: ${locale}`, async ({
                context,
                page,
            }) => {
                const labels = getMessages(locale).auth
                const requests: string[] = []
                let signOutActions = 0
                page.on('request', (request) => {
                    const path = new URL(request.url()).pathname

                    if (path.startsWith('/api/participant/')) {
                        requests.push(`${request.method()} ${path}`)
                    }

                    if (
                        request.method() === 'POST' &&
                        request.headers()['next-action'] !== undefined
                    ) {
                        signOutActions += 1
                    }
                })
                const token = {
                    204: 'cabinet-owner',
                    401: 'cabinet-revoke-expired',
                    502: 'cabinet-revoke-error',
                }[revokeStatus]
                await context.addCookies([
                    {
                        name: sessionCookie,
                        value: token,
                        url: 'http://localhost:3101',
                        httpOnly: true,
                        sameSite: 'Lax',
                    },
                ])
                await page.goto(`/${locale}/auth`)
                await expect(
                    page.getByRole('link', { name: labels.continue, exact: true }),
                ).toBeVisible()
                const initialReads = [...requests]
                await page.evaluate(
                    ({ key, owner }) => {
                        sessionStorage.setItem(key, JSON.stringify({ ownerUserId: owner }))
                    },
                    { key: participantOperationContextKey, owner: ownerUserId },
                )
                await page
                    .getByRole('button', { name: getMessages(locale).shell.accountMenu })
                    .click()
                await page.getByRole('menuitem', { name: labels.signOut }).click()
                const message = revokeStatus === 502 ? labels.revokeUnconfirmed : labels.signedOut
                await expect(page.getByText(message)).toBeVisible()
                await expect(page.getByRole('textbox', { name: labels.email })).toBeVisible()
                const cookies = await context.cookies()
                expect(cookies.some((cookie) => cookie.name === sessionCookie)).toBe(false)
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
                ).toBe(revokeStatus === 502 ? 'revokeUnconfirmed' : 'signedOut')
                const afterLogout = [...requests]
                expect(afterLogout).toEqual(initialReads)
                expect(signOutActions).toBe(1)
                await page.reload()
                await expect(page.getByText(message)).toBeVisible()
                expect(requests).toEqual(afterLogout)
            })
        }
    }

    test('another verified user cannot inherit suspended operation context', async ({ page }) => {
        const labels = getMessages('en').auth
        const requests = await mockSessionLifecycle(page, {
            expired: true,
            nextOwner: '019b1000-0000-7000-8000-000000000002',
        })
        await page.goto('/en/auth')
        await expect(page.getByText(labels.sessionExpired)).toBeVisible()
        await page.evaluate(
            ({ key, owner }) => {
                sessionStorage.setItem(
                    key,
                    JSON.stringify({ ownerUserId: owner, pending: 'opaque-context' }),
                )
            },
            { key: participantOperationContextKey, owner: ownerUserId },
        )
        await enterEmail(page, 'en')
        await page.getByRole('textbox', { name: labels.code }).fill('012345')
        await page.getByRole('button', { name: labels.verifyCode }).click()
        await expect(page).toHaveURL('/en', { timeout: 15_000 })
        expect(
            await page.evaluate(
                (key) => sessionStorage.getItem(key),
                participantOperationContextKey,
            ),
        ).toBeNull()
        expect(requests.filter((request) => request.startsWith('POST'))).toEqual([
            'POST /api/participant/email-codes',
            'POST /api/participant/sessions',
        ])
    })
})

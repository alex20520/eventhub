import type { APIResponse, BrowserContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import {
    participantAccessDisabledKey,
    participantOperationContextKey,
} from '#/modules/participant-session/operation-context'

// Проверки общей сессии используют Next handlers и generated SDK с backend-фикстурой;
// они не подтверждают политику доступа к ресурсам реального Symfony.
test.use({ baseURL: 'http://localhost:3101' })

const baseURL = 'http://localhost:3101'
const sessionCookie = 'eventhub-participant-session'
const sessionPath = '/api/participant/session'
const expiresAt = '2099-01-01T00:00:00Z'
const owners = [
    { id: '019b1000-0000-7000-8000-000000000001', email: 'private-one@example.test' },
    { id: '019b1000-0000-7000-8000-000000000002', email: 'private-two@example.test' },
]
const privateValues = [
    ...owners.map(({ email }) => email),
    'Private participant name',
    '918273645',
    'https://gateway.example.test/private-payment',
    'private-owner-one',
    'private-owner-two',
]

async function setSession(context: BrowserContext, token: string) {
    await context.addCookies([
        { name: sessionCookie, value: token, url: baseURL, httpOnly: true, sameSite: 'Lax' },
    ])
}

async function expectPrivateResponse(response: APIResponse, status: number, body: unknown) {
    expect(response.status()).toBe(status)
    expect(response.headers()['cache-control']).toBe('no-store')
    expect(response.headers()['set-cookie']).toBeUndefined()
    expect(await response.json()).toEqual(body)
}

async function browserSession(page: Page) {
    // Default browser cache mode deliberately exercises the response's no-store.
    return page.evaluate(async () => {
        const response = await fetch('/api/participant/session', { credentials: 'same-origin' })
        return {
            status: response.status,
            cacheControl: response.headers.get('cache-control'),
            body: await response.json(),
        }
    })
}

async function browserRegistration(page: Page) {
    return page.evaluate(async (ownerUserId) => {
        const response = await fetch('/api/participant/registrations', {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                'Content-Type': 'application/json',
                'Idempotency-Key': '7ad4604a-0d82-4b27-bdb0-d5a0f72bc4fc',
                'X-Participant-Owner-Id': ownerUserId,
            },
            body: JSON.stringify({
                eventId: 'cabinet-event',
                participants: [{ name: 'Participant A', email: 'cabinet@example.test' }],
            }),
        })
        return {
            status: response.status,
            cacheControl: response.headers.get('cache-control'),
            body: await response.json(),
        }
    }, owners[0]?.id ?? '')
}

test.describe('participant private access boundary', () => {
    for (const method of ['GET', 'POST'] as const) {
        test(`late ${method} A 401 cannot erase the cookie established by login B`, async ({
            context,
            page,
        }) => {
            await setSession(context, method === 'GET' ? 'cabinet-expired' : 'cabinet-owner')
            await page.goto('/en')
            let release: () => void = () => undefined
            let captured: () => void = () => undefined
            let staleHeaders: Record<string, string> = {}
            const releaseResponse = new Promise<void>((resolve) => {
                release = resolve
            })
            const responseCaptured = new Promise<void>((resolve) => {
                captured = resolve
            })
            await page.route(
                method === 'GET'
                    ? '**/api/participant/session'
                    : '**/api/participant/registrations',
                async (route) => {
                    const response = await route.fetch()
                    staleHeaders = response.headers()
                    captured()
                    await releaseResponse
                    await route.fulfill({ response })
                },
                { times: 1 },
            )

            const staleRead = method === 'GET' ? browserSession(page) : browserRegistration(page)
            await responseCaptured

            try {
                const login = await context.request.post('/api/participant/sessions', {
                    headers: { Origin: baseURL },
                    data: { email: 'cabinet-b@example.test', code: '012345' },
                })
                expect(login.status()).toBe(201)
                const cookiesAfterLogin = await context.cookies()
                expect(cookiesAfterLogin.find(({ name }) => name === sessionCookie)?.value).toBe(
                    'cabinet-owner-b',
                )
            } finally {
                release()
            }

            expect(await staleRead).toMatchObject({
                status: 401,
                cacheControl: 'no-store',
                body: { error: { code: 'unauthorized' } },
            })
            expect(staleHeaders['set-cookie']).toBeUndefined()
            const cookiesAfterStaleRead = await context.cookies()
            expect(cookiesAfterStaleRead.find(({ name }) => name === sessionCookie)?.value).toBe(
                'cabinet-owner-b',
            )
            expect(await browserSession(page)).toMatchObject({
                status: 200,
                body: { user: { id: owners[1]?.id, email: 'cabinet-b@example.test' } },
            })
        })
    }

    test('independent cookie sessions never share identity responses or cached errors', async ({
        browser,
        context,
    }) => {
        const other = await browser.newContext({ baseURL })

        try {
            await setSession(context, 'private-owner-one')
            await setSession(other, 'private-owner-two')

            for (const current of [context, other, context, other]) {
                const owner = owners[current === context ? 0 : 1]
                await expectPrivateResponse(await current.request.get(sessionPath), 200, {
                    user: { ...owner, roles: ['ROLE_PARTICIPANT'] },
                    expiresAt,
                })
            }

            await setSession(other, 'private-expired')
            await expectPrivateResponse(await other.request.get(sessionPath), 401, {
                error: { code: 'unauthorized' },
            })
            const cookies = await other.cookies()
            expect(cookies.find(({ name }) => name === sessionCookie)?.value).toBe(
                'private-expired',
            )
            await expectPrivateResponse(await context.request.get(sessionPath), 200, {
                user: { ...owners[0], roles: ['ROLE_PARTICIPANT'] },
                expiresAt,
            })

            await setSession(other, 'private-unavailable')
            await expectPrivateResponse(await other.request.get(sessionPath), 502, {
                error: { code: 'identity_unavailable' },
            })
            await other.clearCookies()
            await expectPrivateResponse(await other.request.get(sessionPath), 401, {
                error: { code: 'unauthorized' },
            })
        } finally {
            await other.close()
        }
    })

    test('browser re-reads identity after cookie owner changes and never reuses a successful response after 401', async ({
        context,
        page,
    }) => {
        await setSession(context, 'private-owner-one')
        await page.goto('/en/auth')
        await expect(
            page.getByRole('link', { name: getMessages('en').auth.continue, exact: true }),
        ).toBeVisible()

        for (const [token, owner] of [
            ['private-owner-one', owners[0]],
            ['private-owner-two', owners[1]],
        ] as const) {
            await setSession(context, token)
            expect(await browserSession(page)).toEqual({
                status: 200,
                cacheControl: 'no-store',
                body: { user: { ...owner, roles: ['ROLE_PARTICIPANT'] }, expiresAt },
            })
        }

        await setSession(context, 'private-expired')
        expect(await browserSession(page)).toEqual({
            status: 401,
            cacheControl: 'no-store',
            body: { error: { code: 'unauthorized' } },
        })
        await page.reload()
        await expect(page.getByText(getMessages('en').auth.sessionExpired)).toBeVisible()
        await expect(
            page.getByRole('link', { name: getMessages('en').auth.continue, exact: true }),
        ).toHaveCount(0)
    })

    test('auth continuation HTML and metadata contain no private fields for either cookie owner', async ({
        browser,
        context,
    }) => {
        const other = await browser.newContext({ baseURL })
        const target = '/en/registration-groups/7ad4604a-0d82-4b27-bdb0-d5a0f72bc4fc/result'
        const path = `/en/auth?${new URLSearchParams({ returnTo: target })}`

        try {
            await setSession(context, 'private-owner-one')
            await setSession(other, 'private-owner-two')

            for (const current of [context, other]) {
                const response = await current.request.get(path)
                expect(response.status()).toBe(200)
                const html = await response.text()
                const page = await current.newPage()
                await page.goto(path)
                await expect(
                    page.getByRole('link', { name: getMessages('en').auth.continue, exact: true }),
                ).toBeVisible()
                await expect(page).toHaveTitle(`${getMessages('en').auth.eyebrow} · EventHub`)

                const rendered = await page.content()

                for (const value of privateValues) {
                    expect(html).not.toContain(value)
                    expect(rendered).not.toContain(value)
                }

                expect(await page.locator('meta[name="robots"]').getAttribute('content')).toContain(
                    'noindex',
                )
            }
        } finally {
            await other.close()
        }
    })

    test('owner change discards context and 401 blocks continuation even if a valid cookie reappears', async ({
        context,
        page,
    }) => {
        const labels = getMessages('en').auth
        const mutations: string[] = []
        page.on('request', (request) => {
            if (request.method() !== 'GET') {
                mutations.push(`${request.method()} ${new URL(request.url()).pathname}`)
            }
        })
        await setSession(context, 'private-owner-one')
        await page.goto('/en/auth')
        await expect(page.getByRole('link', { name: labels.continue, exact: true })).toBeVisible()
        await page.evaluate(
            ({ key, ownerUserId }) => {
                sessionStorage.setItem(
                    key,
                    JSON.stringify({ ownerUserId, pending: 'private draft' }),
                )
            },
            { key: participantOperationContextKey, ownerUserId: owners[0]?.id },
        )

        await setSession(context, 'private-owner-two')
        await page.reload()
        await expect(page.getByRole('link', { name: labels.continue, exact: true })).toBeVisible()
        expect(
            await page.evaluate(
                (key) => sessionStorage.getItem(key),
                participantOperationContextKey,
            ),
        ).toBeNull()

        await page.evaluate(
            ({ key, ownerUserId }) => {
                sessionStorage.setItem(
                    key,
                    JSON.stringify({ ownerUserId, pending: 'suspended draft' }),
                )
            },
            { key: participantOperationContextKey, ownerUserId: owners[1]?.id },
        )
        await setSession(context, 'private-expired')
        await page.reload()
        await expect(page.getByText(labels.sessionExpired)).toBeVisible()
        expect(
            await page.evaluate((key) => sessionStorage.getItem(key), participantAccessDisabledKey),
        ).toBe('expired')

        await setSession(context, 'private-owner-two')
        await page.reload()
        await expect(page.getByText(labels.sessionExpired)).toBeVisible()
        await expect(page.getByRole('link', { name: labels.continue, exact: true })).toHaveCount(0)
        expect(
            await page.evaluate(
                (key) => JSON.parse(sessionStorage.getItem(key) ?? 'null'),
                participantOperationContextKey,
            ),
        ).toEqual({ ownerUserId: owners[1]?.id, pending: 'suspended draft' })
        expect(mutations).toEqual([])
    })
})

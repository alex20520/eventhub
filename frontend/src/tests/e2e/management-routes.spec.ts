import type { APIRequestContext, BrowserContext, Page } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { expect as playwrightExpect, test } from '@playwright/test'
import { z } from 'zod'

import { getMessages } from '#/i18n/messages'
import { getHistoryMessages } from '#/modules/management/history-messages'

/* oxlint-disable vitest/prefer-each -- Playwright не предоставляет test.each. */

const expect = playwrightExpect.configure({ timeout: 30_000 })
const baseURL = 'http://localhost:3101'
const fixtureURL = 'http://127.0.0.1:4101/fixtures/management-routes'
const registrationId = '019b1000-0000-7000-8000-000000000003'
test.use({ baseURL })

const routes = [
    { role: 'organizer', kind: 'events', path: '/organizer?page=2', api: '/organizer/events' },
    { role: 'admin', kind: 'events', path: '/admin?page=2', api: '/admin/events' },
    ...(['organizer', 'admin'] as const).map((role) => ({
        role,
        kind: 'participants' as const,
        path: `/${role}/events/cabinet-event/participants?status=confirmed%2Cexpired&page=2`,
        api: `/${role}/events/cabinet-event/participants`,
    })),
    {
        role: 'admin',
        kind: 'history',
        path: `/admin/registrations/${registrationId}?page=2&listPage=3&status=expired`,
        api: `/admin/registrations/${registrationId}/history`,
    },
] as const

type Route = (typeof routes)[number]

async function scenario(request: APIRequestContext, role: string, status = 200) {
    const token = `cabinet-routes-${crypto.randomUUID()}`
    const url = `${fixtureURL}/${token}`
    const response = await request.put(url, { data: { role, status } })
    expect(response.status()).toBe(204)
    return { token, url }
}

async function setSession(context: BrowserContext, token: string) {
    await context.addCookies([
        { name: 'eventhub-participant-session', value: token, url: baseURL, httpOnly: true },
    ])
}

async function signIn(page: Page, locale: Locale, token: string) {
    const labels = getMessages(locale).auth
    await page.getByRole('textbox', { name: labels.email }).fill(`${token}@example.test`)
    await page.getByRole('button', { name: labels.sendCode }).click()
    await page.getByRole('textbox', { name: labels.code }).fill('012345')
    await page.getByRole('button', { name: labels.verifyCode }).click()
}

async function expectReady(page: Page, locale: Locale, route: Route) {
    const labels = getMessages(locale)
    const main = page.getByRole('main')

    if (route.kind === 'events') {
        await expect(
            main.getByRole('heading', { name: labels.management[route.role], exact: true }),
        ).toBeVisible()
        await expect(
            main.getByText(locale === 'ru' ? 'Рабочее событие' : 'Management event', {
                exact: true,
            }),
        ).toBeVisible()
    } else if (route.kind === 'participants') {
        await expect(main.getByText('Management participant', { exact: true })).toBeVisible()
        await expect(
            main.getByRole('button', { name: labels.management.refreshParticipants }),
        ).toHaveCount(0)
        await expect(
            main.getByRole('button', { name: labels.management.retry, exact: true }),
        ).toHaveCount(0)
    } else {
        await expect(
            main.getByText('Алексей Смирнов · a.smirnov@example.com', { exact: true }),
        ).toBeVisible()
        await expect(
            main.getByText(
                getHistoryMessages(locale)
                    .range.replace('{from}', '21')
                    .replace('{to}', '25')
                    .replace('{total}', '25'),
                { exact: true },
            ),
        ).toBeVisible()
    }

    await expect(page.locator('html')).toHaveAttribute('lang', locale)
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
}

async function expectOnlyScope(
    request: APIRequestContext,
    url: string,
    route: Route,
    locale: Locale,
) {
    const response = await request.get(url)
    const reads = z
        .array(z.object({ method: z.string(), path: z.string(), search: z.string() }))
        .parse(await response.json())
    expect(reads.length).toBeGreaterThan(0)

    for (const read of reads) {
        expect(read.method).toBe('GET')
        expect(read.path).toBe(`/api/v1${route.api}`)
        const search = new URLSearchParams(read.search)
        expect(search.get('locale')).toBe(locale)
        expect(search.get('page_size')).toBe('20')
        expect(search.get('page')).toBe('2')

        if (route.kind === 'participants') {
            expect(search.get('status')).toBe('confirmed,expired')
        }
    }
}

for (const locale of ['ru', 'en'] as const) {
    test(`разделяет роль администратора и организатора при прямом открытии: ${locale}`, async ({
        context,
        page,
        request,
    }) => {
        const fixture = await scenario(request, 'admin')
        const organizer = routes[0]

        try {
            await setSession(context, fixture.token)
            await page.goto(`/${locale}${organizer.path}`)
            await expect(page.getByRole('main').getByRole('alert')).toHaveText(
                getMessages(locale).management.forbidden,
            )
            await expectOnlyScope(request, fixture.url, organizer, locale)
        } finally {
            await page.goto('about:blank')
            await request.delete(fixture.url)
        }

        const second = await scenario(request, 'organizer')
        const history = routes.at(-1)!

        try {
            await setSession(context, second.token)
            await page.goto(`/${locale}${history.path}`)
            await expect(page.getByRole('main').getByRole('alert')).toHaveText(
                getMessages(locale).management.forbidden,
            )
            await expectOnlyScope(request, second.url, history, locale)
        } finally {
            await request.delete(second.url)
        }
    })

    test(`не переносит персональный ID прямого рабочего URL во вход: ${locale}`, async ({
        page,
    }) => {
        for (const path of [
            `/${locale}/organizer/events/mail.pii%40example.test/participants`,
            `/${locale}/admin/registrations/mail.pii%40example.test`,
        ]) {
            await page.goto(path)
            await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
            expect(new URL(page.url()).searchParams.get('returnTo')).toBe(`/${locale}`)
            await expect(
                page.getByRole('textbox', { name: getMessages(locale).auth.email }),
            ).toBeVisible()
        }
    })

    for (const route of routes) {
        const target = `/${locale}${route.path}`

        test(`возвращает после общего входа на прямой рабочий URL и запрещает индексацию: ${target}`, async ({
            page,
            request,
        }) => {
            test.setTimeout(90_000)
            const fixture = await scenario(request, route.role)

            try {
                await page.goto(target)
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
                await expect(page.locator('meta[name="robots"]')).toHaveAttribute(
                    'content',
                    /noindex/,
                )
                await signIn(page, locale, fixture.token)
                await expect(page).toHaveURL(target)
                await expectReady(page, locale, route)
                const response = await page.reload()
                await expectReady(page, locale, route)
                expect(response?.headers()['cache-control']).toContain('no-store')
                expect(await response?.text()).not.toContain(fixture.token)
                await expectOnlyScope(request, fixture.url, route, locale)
            } finally {
                await request.delete(fixture.url)
            }
        })

        test(`при серверном 401 требует новый общий вход с исходным returnTo: ${target}`, async ({
            context,
            page,
            request,
        }) => {
            const fixture = await scenario(request, route.role, 401)

            try {
                await setSession(context, fixture.token)
                await page.goto(target)
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
                expect(new URL(page.url()).searchParams.get('reauth')).toBe('1')
                await expect(
                    page.getByRole('textbox', { name: getMessages(locale).auth.email }),
                ).toBeVisible()
                await expectOnlyScope(request, fixture.url, route, locale)
            } finally {
                await request.delete(fixture.url)
            }
        })

        for (const status of route.kind === 'events' ? [403] : [403, 404]) {
            test(`показывает ${status} без закрытых данных и запроса от другой роли: ${target}`, async ({
                context,
                page,
                request,
            }) => {
                const fixture = await scenario(request, route.role, status)

                try {
                    await setSession(context, fixture.token)
                    const response = await page.goto(target)
                    const html = await response?.text()
                    const labels = getMessages(locale)
                    const unavailable =
                        route.kind === 'history'
                            ? labels.cabinet.unavailable
                            : labels.management.missingEvent
                    const message = status === 403 ? labels.management.forbidden : unavailable
                    const main = page.getByRole('main')
                    await expect(main.getByRole('alert')).toHaveText(message)
                    await expect(main.getByRole('table')).toHaveCount(0)
                    await expect(
                        main.getByText('a.smirnov@example.com', { exact: true }),
                    ).toHaveCount(0)
                    await expect(page.locator('meta[name="robots"]')).toHaveAttribute(
                        'content',
                        /noindex/,
                    )
                    expect(html).not.toMatch(
                        /SECRET|foreign@example.test|Management participant|a.smirnov@example.com/,
                    )
                    await expectOnlyScope(request, fixture.url, route, locale)
                } finally {
                    await request.delete(fixture.url)
                }
            })
        }

        test(`при клиентском 401 скрывает рабочие данные и предлагает безопасный вход: ${target}`, async ({
            context,
            page,
            request,
        }) => {
            const fixture = await scenario(request, route.role)

            try {
                await setSession(context, fixture.token)
                await page.route('**/api/participant/session', async (intercept) =>
                    intercept.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } }),
                )
                await page.goto(target)
                const main = page.getByRole('main')
                const labels = getMessages(locale).auth
                await expect(main.getByText(labels.sessionExpired, { exact: true })).toBeVisible()
                await expect(main.getByRole('table')).toHaveCount(0)
                const login = main.getByRole('link', { name: labels.eyebrow, exact: true })
                await expect(login).toHaveAttribute(
                    'href',
                    `/${locale}/auth?${new URLSearchParams({ returnTo: target })}`,
                )
                await login.click()
                await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
                expect(new URL(page.url()).searchParams.get('returnTo')).toBe(target)
                await expect(page.getByRole('textbox', { name: labels.email })).toBeVisible()
            } finally {
                await request.delete(fixture.url)
            }
        })
    }

    test(`отклоняет внешний returnTo и персональные параметры рабочих маршрутов: ${locale}`, async ({
        context,
        page,
        request,
    }) => {
        test.setTimeout(90_000)
        const fixture = await scenario(request, 'admin')

        try {
            for (const returnTo of [
                'https://evil.example/admin',
                '//evil.example/admin',
                `/${locale}/admin/registrations/${registrationId}?email=private@example.test`,
                `/${locale}/organizer/events/mail.pii%40example.test/participants`,
            ]) {
                await context.clearCookies()
                await page.goto(`/${locale}/auth?${new URLSearchParams({ returnTo })}`)
                await signIn(page, locale, fixture.token)
                await expect(page).toHaveURL(`/${locale}`)
            }
        } finally {
            await request.delete(fixture.url)
        }
    })
}

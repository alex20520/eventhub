import type { APIRequestContext, BrowserContext, Page } from '@playwright/test'

import { expect as playwrightExpect, test } from '@playwright/test'
import { z } from 'zod'

import { getMessages } from '#/i18n/messages'

/* oxlint-disable vitest/prefer-each -- Playwright не предоставляет test.each. */
/* oxlint-disable unicorn/prefer-global-this -- Window содержит типы браузерных проб, исполняемых в странице. */

const expect = playwrightExpect.configure({ timeout: 30_000 })
const baseURL = process.env.CATALOG_TEST_URL ?? 'http://localhost:3101'
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const journalSchema = z.array(
    z.object({ method: z.string(), path: z.string(), search: z.string() }),
)
test.use({ baseURL })
test.setTimeout(90_000)

declare global {
    interface Window {
        managementExportProbe: {
            aborted: number
            completed: number
            created: string[]
            revoked: string[]
            started: number
            release?: () => void
        }
        recordManagementAbort: () => Promise<void>
    }
}

async function holdPreparedCsv(page: Page) {
    await page.addInitScript(() => {
        const probe: Window['managementExportProbe'] = {
            started: 0,
            completed: 0,
            aborted: 0,
            created: [],
            revoked: [],
        }
        window.managementExportProbe = probe
        const fetch = window.fetch.bind(window)

        window.fetch = async (...args) => {
            const input = args[0]
            const resource = input instanceof URL ? input.href : input
            const url = typeof resource === 'string' ? resource : resource.url

            if (url.includes('/participants/export?')) {
                args[1]?.signal?.addEventListener('abort', () => {
                    probe.aborted += 1
                })
            }
            return fetch(...args)
        }

        // oxlint-disable-next-line typescript/unbound-method -- Исходный метод вызывается ниже с тем же Response через call(this).
        const { blob } = Response.prototype

        Response.prototype.blob = async function readPreparedBlob() {
            const prepared = await blob.call(this)

            if (this.headers.get('content-type')?.startsWith('text/csv')) {
                probe.started += 1
                await new Promise<void>((resolve) => {
                    probe.release = resolve
                })
                probe.completed += 1
            }
            return prepared
        }

        const create = URL.createObjectURL.bind(URL)

        URL.createObjectURL = (value) => {
            const url = create(value)
            probe.created.push(url)
            return url
        }

        const revoke = URL.revokeObjectURL.bind(URL)

        URL.revokeObjectURL = (url) => {
            probe.revoked.push(url)
            revoke(url)
        }
    })
    await page.route('**/participants/export?*', async (route) =>
        route.fulfill({
            status: 200,
            body: 'e-mail;имя;дата записи;статус записи\r\n',
            headers: {
                'Content-Type': 'text/csv',
                'X-Export-Bytes': '63',
                'Content-Disposition':
                    'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
            },
        }),
    )
}

async function managementSession(
    request: APIRequestContext,
    role: 'admin' | 'organizer',
    owner = ownerUserId,
) {
    const token = `cabinet-routes-${crypto.randomUUID()}`
    const url = `http://127.0.0.1:4101/fixtures/management-routes/${token}`
    const response = await request.put(url, { data: { role, ownerUserId: owner } })
    expect(response.status()).toBe(204)
    return { token, url }
}

async function updateSession(
    request: APIRequestContext,
    url: string,
    data: { role?: null; status?: number },
) {
    const response = await request.patch(url, { data })
    expect(response.status()).toBe(204)
}

async function journal(request: APIRequestContext, url: string) {
    const response = await request.get(url)
    return journalSchema.parse(await response.json())
}

async function setSession(context: BrowserContext, token: string) {
    await context.addCookies([
        { name: 'eventhub-participant-session', value: token, url: baseURL, httpOnly: true },
    ])
}

test('выход в соседней вкладке скрывает список, старый GET и Back не возвращают участников', async ({
    context,
    page,
}) => {
    test.setTimeout(90_000)
    const labels = getMessages('en')
    let abortCount = 0
    await page.exposeFunction('recordManagementAbort', () => {
        abortCount += 1
    })
    await page.addInitScript(() => {
        const fetch = window.fetch.bind(window)

        window.fetch = async (...args) => {
            const input = args[0]
            const resource = input instanceof URL ? input.href : input
            const url = typeof resource === 'string' ? resource : resource.url

            if (url.includes('/api/participant/management-events/')) {
                args[1]?.signal?.addEventListener('abort', () => {
                    void window.recordManagementAbort()
                })
            }
            return fetch(...args)
        }
    })
    const cookie = {
        name: 'eventhub-participant-session',
        url: baseURL,
        httpOnly: true,
        sameSite: 'Lax' as const,
    }
    await context.addCookies([{ ...cookie, value: 'cabinet-owner' }])
    const path = '/en/organizer/events/cabinet-event/participants'
    await page.goto(path)
    const seat = page.getByText('Management participant', { exact: false })
    await expect(seat).toBeVisible()
    const other = await context.newPage()
    await other.goto('/en/cabinet')
    const ready = Promise.withResolvers<undefined>()
    const resume = Promise.withResolvers<undefined>()
    await page.route('**/api/participant/management-events/**', async (route) => {
        const response = await route.fetch()
        ready.resolve(undefined)
        await resume.promise
        await route.fulfill({ response })
    })
    await page.getByRole('combobox', { name: labels.management.statusLabel }).click()
    await page
        .getByRole('option', { name: labels.management.statuses.cancelled, exact: true })
        .click()
    await page.keyboard.press('Escape')
    await ready.promise
    const previousAborts = abortCount

    try {
        await other.getByRole('button', { name: labels.shell.accountMenu }).click()
        await other.getByRole('menuitem', { name: labels.auth.signOut }).click()
        await expect(page.getByRole('button', { name: labels.shell.accountMenu })).toHaveCount(0)
        await expect(seat).toHaveCount(0)
        await expect.poll(() => abortCount).toBeGreaterThan(previousAborts)
    } finally {
        resume.resolve(undefined)
    }

    await other.goto('/en/auth?returnTo=%2Fen%2Fcabinet')
    await other.getByRole('textbox', { name: labels.auth.email }).fill('cabinet-b@example.test')
    await other.getByRole('button', { name: labels.auth.sendCode }).click()
    await other.getByRole('textbox', { name: labels.auth.code }).fill('012345')
    await other.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect(
        other.getByRole('main').getByText('Cabinet event B', { exact: true }),
    ).toBeVisible()
    await expect(seat).toHaveCount(0)
    await page.goto(path)
    await expect(page.getByText(labels.management.forbidden)).toBeVisible()
    await page.goto('/en')
    await page.goBack()
    await expect(page.getByText(labels.management.forbidden)).toBeVisible()
    await expect(seat).toHaveCount(0)
})

test('Back после отзыва назначения скрывает участников до проверки той же сессии', async ({
    context,
    page,
    request,
}) => {
    test.setTimeout(90_000)
    const token = `cabinet-assignment-${crypto.randomUUID()}`
    const labels = getMessages('en')
    const fixture = `http://127.0.0.1:4101/fixtures/assignment/${token}`
    await context.addCookies([
        { name: 'eventhub-participant-session', value: token, url: baseURL, httpOnly: true },
    ])
    const path = '/en/organizer/events/cabinet-event/participants'
    await page.goto(path)
    const seat = page.getByText('Management participant', { exact: false })
    await expect(seat).toBeVisible()
    await page.getByRole('button', { name: labels.shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: labels.shell.myEvents, exact: true }).click()
    await expect(page).toHaveURL('/en/cabinet')
    await expect(seat).toBeHidden()
    await expect(page.getByRole('main').getByText('Cabinet event', { exact: true })).toBeVisible()
    const revoked = await request.post(fixture)
    expect(revoked.ok()).toBe(true)
    const pending = Promise.withResolvers<undefined>()
    const release = Promise.withResolvers<undefined>()
    await page.route('**/en/organizer/events/cabinet-event/participants**', async (route) => {
        const response = await route.fetch()
        pending.resolve(undefined)
        await release.promise
        await route.fulfill({ response })
    })

    try {
        await page.evaluate((target) => {
            const watch = () => {
                if (
                    location.pathname === target &&
                    // oxlint-disable-next-line unicorn/prefer-dom-node-text-content -- Проверяем видимый текст, пропуская скрытые Activity.
                    document.body.innerText.includes('Management participant')
                ) {
                    document.body.dataset.staleParticipant = 'visible'
                    return
                }

                requestAnimationFrame(watch)
            }

            requestAnimationFrame(watch)
            history.back()
        }, path)
        await pending.promise
        await expect(seat).toBeHidden()
        await expect(page.getByText(labels.management.forbidden)).toBeHidden()
        release.resolve(undefined)
        await expect(page.getByText(labels.management.forbidden)).toBeVisible()
        await expect(seat).toBeHidden()
        await expect(page.locator('body')).not.toHaveAttribute('data-stale-participant', 'visible')
    } finally {
        release.resolve(undefined)
        await request.delete(fixture)
    }
})

test('из административной карточки возвращается выбранный набор статусов и страница', async ({
    context,
    page,
}) => {
    test.setTimeout(90_000)
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            url: baseURL,
            value: 'cabinet-management-admin',
            httpOnly: true,
        },
    ])
    const list = '/en/admin/events/cabinet-event/participants?status=confirmed%2Cexpired&page=2'
    const id = '019b1000-0000-7000-8000-000000000003'
    await page.goto(list)
    await page.getByRole('link', { name: id }).click()
    await expect(page).toHaveURL(new RegExp(`/admin/registrations/${id}\\?`), { timeout: 30_000 })
    await expect(
        page.getByRole('button', { name: /Refresh registration|Refresh card/ }),
    ).toHaveCount(0)
    const refreshed = page.waitForResponse((response) =>
        response.url().includes(`/management-registrations/${id}/history?`),
    )
    await page.evaluate(() => {
        window.dispatchEvent(new Event('blur'))
        window.dispatchEvent(new Event('focus'))
    })
    const response = await refreshed
    expect(response.status()).toBe(200)
    await page
        .getByRole('link', { name: getMessages('en').management.participants, exact: true })
        .click()
    await expect(page).toHaveURL(list, { timeout: 30_000 })
    await expect(page.getByRole('link', { name: id })).toBeVisible()
})

test('отзыв роли при preview очищает административную карточку и запрещает подтверждение', async ({
    context,
    page,
    request,
}) => {
    const current = await managementSession(request, 'admin')
    const labels = getMessages('en')

    try {
        await setSession(context, current.token)
        await page.goto(`/en/admin/registrations/${registrationId}`)
        const participant = page.getByText('Алексей Смирнов · a.smirnov@example.com', {
            exact: true,
        })
        await expect(participant).toBeVisible()
        await updateSession(request, current.url, { role: null, status: 403 })
        await page
            .getByRole('button', { name: labels.cabinet.cancellationPreview.open, exact: true })
            .click()
        await expect(page.getByText(labels.management.forbidden)).toBeVisible()
        await expect(participant).toHaveCount(0)
        await expect(page.getByRole('dialog')).toHaveCount(0)
        await expect(
            page.getByRole('button', {
                name: labels.cabinet.cancellationPreview.open,
                exact: true,
            }),
        ).toHaveCount(0)
        expect(await journal(request, current.url)).not.toContainEqual(
            expect.objectContaining({ method: 'POST' }),
        )
    } finally {
        await request.delete(current.url)
    }
})

for (const stage of ['preflight', 'server'] as const) {
    test(`старая отмена не выполняется от нового пользователя: проверка ${stage}`, async ({
        context,
        page,
        request,
    }) => {
        const current = await managementSession(request, 'admin')
        const next = await managementSession(
            request,
            'admin',
            '019b1000-0000-7000-8000-000000000002',
        )
        const labels = getMessages('en')
        let commands = 0
        page.on('request', (outgoing) => {
            if (outgoing.method() === 'POST' && outgoing.headers()['next-action'] !== undefined) {
                commands += 1
            }
        })

        try {
            await setSession(context, current.token)
            await page.goto(`/en/admin/registrations/${registrationId}`)
            await expect(page.getByRole('button', { name: labels.shell.accountMenu })).toBeVisible()
            await page
                .getByRole('button', { name: labels.cabinet.cancellationPreview.open, exact: true })
                .click()
            const confirm = page.getByRole('dialog').getByRole('button', {
                name: labels.cabinet.cancellationPreview.confirm,
                exact: true,
            })
            await expect(confirm).toBeEnabled()

            if (stage === 'preflight') {
                await setSession(context, next.token)
            } else {
                await page.route(
                    '**/api/participant/session',
                    async (route) => {
                        const response = await route.fetch()
                        await setSession(context, next.token)
                        await route.fulfill({ response })
                    },
                    { times: 1 },
                )
            }

            await confirm.click()
            await expect(page.getByRole('dialog')).toHaveCount(0)
            await expect
                .poll(async () =>
                    page.evaluate(() =>
                        sessionStorage.getItem('eventhub-participant-cancellations'),
                    ),
                )
                .toBeNull()
            expect(commands).toBe(stage === 'preflight' ? 0 : 1)
            const requestsA = await journal(request, current.url)
            const requestsB = await journal(request, next.url)
            expect(
                [...requestsA, ...requestsB].filter(
                    (item: { method: string }) => item.method === 'POST',
                ),
            ).toEqual([])
            const cookies = await context.cookies()
            expect(
                cookies.find((cookie) => cookie.name === 'eventhub-participant-session')?.value,
            ).toBe(next.token)
            await page.unroute('**/api/participant/session')
            const response = await page.evaluate(async (owner) => {
                const result = await fetch(
                    '/api/participant/registrations/019b1000-0000-7000-8000-000000000003/cancellation',
                    {
                        method: 'POST',
                        headers: {
                            'x-participant-owner-id': owner,
                            'Idempotency-Key': crypto.randomUUID(),
                        },
                    },
                )
                const body: unknown = await result.json()
                return { status: result.status, body }
            }, ownerUserId)
            expect(response).toMatchObject({
                status: 409,
                body: { error: { code: 'session_context_changed' } },
            })
            const after = await journal(request, next.url)
            expect(after.filter((item) => item.method === 'POST')).toEqual([])
        } finally {
            await request.delete(current.url)
            await request.delete(next.url)
        }
    })
}

test('отказ назначения при обновлении останавливает CSV и игнорирует его поздний ответ', async ({
    context,
    page,
    request,
}) => {
    const current = await managementSession(request, 'organizer')
    const labels = getMessages('en')
    const downloads: string[] = []
    page.on('download', (download) => downloads.push(download.suggestedFilename()))

    try {
        await holdPreparedCsv(page)
        await setSession(context, current.token)
        await page.goto('/en/organizer/events/cabinet-event/participants')
        await expect(page.getByText('Management participant', { exact: true })).toBeVisible()
        await page.getByRole('button', { name: labels.management.exportOpen }).click()
        await page.getByRole('button', { name: labels.management.exportCsv, exact: true }).click()
        await expect
            .poll(async () => page.evaluate(() => window.managementExportProbe.started))
            .toBe(1)
        await page
            .getByRole('button', { name: labels.management.exportClose, exact: true })
            .last()
            .click()
        await updateSession(request, current.url, { status: 403 })
        await page.bringToFront()
        await page.evaluate(() => window.dispatchEvent(new Event('focus')))
        await expect(page.getByText(labels.management.forbidden)).toBeVisible()
        await expect(page.getByText('Management participant', { exact: true })).toHaveCount(0)
        await expect
            .poll(async () => page.evaluate(() => window.managementExportProbe.aborted))
            .toBe(1)
        await page.evaluate(() => window.managementExportProbe.release?.())
        await expect
            .poll(async () => page.evaluate(() => window.managementExportProbe.completed))
            .toBe(1)
        await expect(page.getByRole('button', { name: labels.management.exportOpen })).toHaveCount(
            0,
        )
        expect(downloads).toEqual([])
        expect(await page.evaluate(() => window.managementExportProbe.created)).toEqual([])
    } finally {
        await page.evaluate(() => window.managementExportProbe.release?.())
        await request.delete(current.url)
    }
})

for (const change of ['login', 'logout'] as const) {
    test(`подготовленный CSV и прежние данные удаляются при ${change} в соседней вкладке`, async ({
        context,
        page,
        request,
    }) => {
        const current = await managementSession(request, 'organizer')
        const labels = getMessages('en')
        const downloads: string[] = []
        page.on('download', (download) => downloads.push(download.suggestedFilename()))

        try {
            await holdPreparedCsv(page)
            await setSession(context, current.token)
            await page.goto('/en/organizer/events/cabinet-event/participants')
            await expect(page.getByText('Management participant', { exact: true })).toBeVisible()
            const other = await context.newPage()
            await other.goto('/en/cabinet')
            await page.getByRole('button', { name: labels.management.exportOpen }).click()
            await page
                .getByRole('button', { name: labels.management.exportCsv, exact: true })
                .click()
            await expect
                .poll(async () => page.evaluate(() => window.managementExportProbe.started))
                .toBe(1)

            if (change === 'logout') {
                await other.getByRole('button', { name: labels.shell.accountMenu }).click()
                await other.getByRole('menuitem', { name: labels.auth.signOut }).click()
                await expect(page.getByRole('main').getByText(labels.auth.signedOut)).toBeVisible()
            } else {
                await other.goto('/en/auth?returnTo=%2Fen%2Fcabinet&reauth=1')
                await other
                    .getByRole('textbox', { name: labels.auth.email })
                    .fill('cabinet-b@example.test')
                await other.getByRole('button', { name: labels.auth.sendCode }).click()
                await other.getByRole('textbox', { name: labels.auth.code }).fill('012345')
                await other.getByRole('button', { name: labels.auth.verifyCode }).click()
                await expect(
                    other.getByRole('main').getByText('Cabinet event B', { exact: true }),
                ).toBeVisible()
                await expect(page.getByText(labels.management.forbidden)).toBeVisible()
            }

            await expect(page.getByText('Management participant', { exact: true })).toHaveCount(0)
            await expect(page.getByRole('dialog')).toHaveCount(0)
            await expect
                .poll(async () => page.evaluate(() => window.managementExportProbe.aborted))
                .toBe(1)
            await page.evaluate(() => window.managementExportProbe.release?.())
            await expect
                .poll(async () => page.evaluate(() => window.managementExportProbe.completed))
                .toBe(1)
            expect(await page.evaluate(() => window.managementExportProbe.created)).toEqual([])
            expect(downloads).toEqual([])
        } finally {
            await page.evaluate(() => window.managementExportProbe.release?.())
            await request.delete(current.url)
        }
    })
}

import type { BrowserContext, Page, Request } from '@playwright/test'
import type { CancelRegistrationResponse, MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'
import { zCancelRegistrationResponse, zMyRegistrationResponse } from '@repo/api/schemas'

import { getMessages } from '#/i18n/messages'
import { cancellationOperationContextKey } from '#/modules/participant-session/operation-context'

// Ответы GET и отмены заданы UI-фикстурами; общий вход и возврат выполняет приложение Next.
test.use({ baseURL: 'http://localhost:3101' })

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const cancellationPath = `/api/participant/registrations/${registrationId}/cancellation`
const readPath = `/api/participant/registrations/${registrationId}`
const now = '2026-12-03T10:00:00Z'
const cancelledAt = '2026-12-03T09:55:00Z'
const startsAt = '2026-12-03T10:10:00Z'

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

function acceptedResult(): CancelRegistrationResponse {
    return zCancelRegistrationResponse.parse({
        cancellation: {
            cancellationId: '019b1000-0000-7000-8000-000000000010',
            registrationId,
            groupId: '019b1000-0000-7000-8000-000000000004',
            status: 'cancelled',
            cancelledAt,
            actorId: ownerUserId,
            startsAtAtCancellation: startsAt,
            refundWindow: 'less_than_24h',
        },
        financial: {
            status: 'not_required',
            reason: 'free_seat',
            payments: [],
            refunds: [],
        },
        refunds: [],
    })
}

async function savedContext(page: Page) {
    return page.evaluate((key) => sessionStorage.getItem(key), cancellationOperationContextKey)
}

async function prepare(page: Page, context: BrowserContext, locale: Locale) {
    await setSession(context)
    await page.clock.setFixedTime(new Date('2026-12-03T09:54:00Z'))
    const response = await page.request.get(`${readPath}?locale=${locale}`, {
        headers: { 'x-participant-owner-id': ownerUserId },
    })
    expect(response.status()).toBe(200)
    const { registration } = zMyRegistrationResponse.parse(await response.json())
    registration.createdAt = '2026-12-01T10:00:00Z'
    registration.event.startsAt = startsAt
    registration.actions.cancel.cutoffAt = cancelledAt
    const labels = getMessages(locale)
    const commands: Request[] = []
    const mutations: string[] = []
    let reads = 0
    let returned = false
    let cancelled = false

    page.on('request', (request) => {
        const path = new URL(request.url()).pathname

        if (path.startsWith('/api/participant/') && request.method() !== 'GET') {
            mutations.push(`${request.method()} ${path}`)
        }

        if (path === cancellationPath && request.method() === 'POST') {
            commands.push(request)
        }
    })

    function currentPlace(): MyRegistrationItem {
        if (!returned) {
            return registration
        }

        const result = acceptedResult()
        return {
            ...registration,
            event: { ...registration.event, startsAt },
            status: cancelled ? 'cancelled' : 'confirmed',
            cancellation: cancelled ? result.cancellation : null,
            financial: cancelled ? result.financial : null,
            actions: {
                ...registration.actions,
                cancel: {
                    allowed: false,
                    reason: cancelled ? 'cancelled' : 'cancellation_closed',
                    cutoffAt: cancelledAt,
                    financialConsequence: null,
                },
            },
        }
    }

    await page.route(new RegExp(`${readPath}(?:\\?.*)?$`), async (route) => {
        reads += 1
        await route.fulfill({ json: { registration: currentPlace() } })
    })
    await page.goto(`/${locale}/cabinet/registrations/${registrationId}`)
    await expect(page.getByRole('main').getByText(registration.participant.email)).toBeVisible()
    await page.getByRole('button', { name: labels.cabinet.cancellationPreview.open }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByText(registration.participant.email)).toBeVisible()
    await dialog.getByRole('checkbox').check()

    return {
        commands,
        dialog,
        labels,
        mutations,
        reads: () => reads,
        returned: (alreadyCancelled = false) => {
            returned = true
            cancelled = alreadyCancelled
        },
        cancelled: () => {
            cancelled = true
        },
    }
}

async function confirmAndExpire(
    page: Page,
    context: BrowserContext,
    scenario: Awaited<ReturnType<typeof prepare>>,
) {
    await page.route(`**${cancellationPath}`, async (route) => {
        await setSession(context, 'cabinet-expired')
        await route.fulfill({ status: 401, json: { error: { code: 'unauthorized' } } })
    })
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
    expect(pending).not.toBeNull()
    expect(JSON.parse(pending!)).toEqual({
        ownerUserId,
        cancellations: [
            {
                registrationId,
                key: scenario.commands[0]!.headers()['idempotency-key'],
                pending: true,
                retryAt: null,
            },
        ],
    })
    expect(scenario.commands).toHaveLength(1)
    return pending
}

async function signIn(page: Page, locale: Locale, sameOwner = true) {
    const labels = getMessages(locale).auth
    await page.getByRole('main').getByRole('link', { name: labels.eyebrow }).click()
    await expect(page).toHaveURL(new RegExp(`/${locale}/auth\\?`))
    expect(new URL(page.url()).searchParams.get('returnTo')).toBe(
        `/${locale}/cabinet/registrations/${registrationId}`,
    )
    await page
        .getByRole('textbox', { name: labels.email })
        .fill(sameOwner ? 'cabinet@example.test' : 'cabinet-b@example.test')
    const codeSent = page.waitForResponse('**/api/participant/email-codes')
    await page.getByRole('button', { name: labels.sendCode }).click()
    const response = await codeSent
    expect(response.status()).toBe(202)
    await page.getByRole('textbox', { name: labels.code }).fill('012345')
    await page.getByRole('button', { name: labels.verifyCode }).click()
    await expect(page).toHaveURL(`/${locale}/cabinet/registrations/${registrationId}`)
}

test.describe('восстановление отмены через общий вход', () => {
    test.describe.configure({ mode: 'default' })

    for (const locale of ['ru', 'en'] as const) {
        test(`${locale}: сохраняет исходную отмену после 401 и явно повторяет принятый replay после cutoff`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            const pending = await confirmAndExpire(page, context, scenario)
            scenario.returned()
            await page.unroute(`**${cancellationPath}`)
            await page.route(`**${cancellationPath}`, async (route) => {
                scenario.cancelled()
                await route.fulfill({ json: acceptedResult() })
            })

            const readsBeforeLogin = scenario.reads()
            await signIn(page, locale)
            await expect.poll(scenario.reads).toBeGreaterThan(readsBeforeLogin)
            expect(scenario.commands).toHaveLength(1)
            expect(await savedContext(page)).toBe(pending)
            const readsBeforeReload = scenario.reads()
            await page.reload()
            await expect.poll(scenario.reads).toBeGreaterThan(readsBeforeReload)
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
            expect(scenario.commands).toHaveLength(1)
            expect(Date.parse(cancelledAt)).toBeLessThan(Date.parse(now))

            const readsBeforeRefresh = scenario.reads()
            await scenario.dialog
                .getByRole('button', { name: scenario.labels.cabinet.retryRead })
                .click()
            await expect.poll(scenario.reads).toBeGreaterThan(readsBeforeRefresh)
            expect(scenario.commands).toHaveLength(1)
            await scenario.dialog
                .getByRole('button', {
                    name: scenario.labels.cabinet.cancellationResult.retryOperation,
                })
                .click()
            await expect(
                scenario.dialog.getByText(scenario.labels.cabinet.cancellationResult.accepted),
            ).toBeVisible()
            await expect(scenario.dialog.locator(`time[datetime="${cancelledAt}"]`)).toHaveCount(1)
            const snapshot = scenario.dialog.getByRole('region', {
                name: scenario.labels.cabinet.cancellationSnapshot.title,
            })
            await expect(snapshot.locator(`time[datetime="${startsAt}"]`)).toHaveCount(1)
            await expect(
                scenario.dialog.getByText(
                    scenario.labels.cabinet.cancellationResult.outcomes.not_required,
                ),
            ).toBeVisible()
            await expect(
                scenario.dialog.getByText(
                    scenario.labels.cabinet.cancellationSnapshot.windows.less_than_24h,
                ),
            ).toBeVisible()
            expect(await savedContext(page)).toBeNull()
            expect(scenario.commands).toHaveLength(2)
            expect(scenario.commands[1]!.headers()['idempotency-key']).toBe(
                scenario.commands[0]!.headers()['idempotency-key'],
            )
            expect(scenario.commands[1]!.headers()['x-participant-owner-id']).toBe(ownerUserId)
            expect(scenario.commands[1]!.postData()).toBeNull()
            expect(scenario.mutations).toEqual([
                `POST ${cancellationPath}`,
                'POST /api/participant/email-codes',
                'POST /api/participant/sessions',
                `POST ${cancellationPath}`,
            ])
        })

        test(`${locale}: удаляет контекст A при входе B без повтора отмены`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            await confirmAndExpire(page, context, scenario)
            await signIn(page, locale, false)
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
            expect(scenario.commands).toHaveLength(1)
            expect(scenario.mutations).toEqual([
                `POST ${cancellationPath}`,
                'POST /api/participant/email-codes',
                'POST /api/participant/sessions',
            ])
        })

        test(`${locale}: останавливает повтор A при смене cookie на B и сохраняет действующий вход B`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            await confirmAndExpire(page, context, scenario)
            scenario.returned()
            await signIn(page, locale)
            await page
                .getByRole('button', { name: scenario.labels.cabinet.cancellationResult.open })
                .click()
            const retry = scenario.dialog.getByRole('button', {
                name: scenario.labels.cabinet.cancellationResult.retryOperation,
            })
            await expect(retry).toBeEnabled()
            await setSession(context, 'cabinet-owner-b')
            await retry.click()
            await expect(
                page.getByRole('main').getByText('Cabinet event B', { exact: true }),
            ).toBeVisible()
            expect(await savedContext(page)).toBeNull()
            expect(scenario.commands).toHaveLength(1)
            expect(scenario.mutations).toEqual([
                `POST ${cancellationPath}`,
                'POST /api/participant/email-codes',
                'POST /api/participant/sessions',
            ])
            const cookies = await context.cookies()
            expect(
                cookies.find((cookie) => cookie.name === 'eventhub-participant-session')?.value,
            ).toBe('cabinet-owner-b')
        })

        test(`${locale}: завершает восстановление по GET отменённого места после входа без новой команды`, async ({
            context,
            page,
        }) => {
            const scenario = await prepare(page, context, locale)
            await confirmAndExpire(page, context, scenario)
            scenario.returned(true)
            const readsBeforeLogin = scenario.reads()
            await signIn(page, locale)
            await expect.poll(scenario.reads).toBeGreaterThan(readsBeforeLogin)
            await page
                .getByRole('button', { name: scenario.labels.cabinet.cancellationResult.open })
                .click()
            await expect(
                scenario.dialog.getByText(scenario.labels.cabinet.cancellationResult.accepted),
            ).toBeVisible()
            await expect(scenario.dialog.locator(`time[datetime="${cancelledAt}"]`)).toHaveCount(1)
            expect(await savedContext(page)).toBeNull()
            await expect(
                scenario.dialog.getByRole('button', {
                    name: scenario.labels.cabinet.cancellationResult.retryOperation,
                }),
            ).toHaveCount(0)
            expect(scenario.commands).toHaveLength(1)
            expect(scenario.mutations).toEqual([
                `POST ${cancellationPath}`,
                'POST /api/participant/email-codes',
                'POST /api/participant/sessions',
            ])
        })
    }
})

import type { BrowserContext, Page, Request, Response } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import {
    participantOperationContextKey,
    paymentOperationContextKey,
} from '#/modules/participant-session/operation-context'

const baseURL = process.env.PAYMENT_RESULT_BASE_URL ?? 'http://localhost:3101'
test.use({ baseURL })
test.setTimeout(90_000)

const groupId = '019b1000-0000-7000-8000-000000000004'
const resource = `/api/participant/event-registrations/${groupId}`
const resultPath = (locale: Locale) => `/${locale}/event-registrations/${groupId}/result`
const cabinetPath = (locale: Locale) => `/${locale}/cabinet/event-registrations/${groupId}`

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

function capture(page: Page) {
    const reads: Request[] = []
    const statuses: Request[] = []
    const commands: Request[] = []
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname

        if (path === resource && request.method() === 'GET') {
            reads.push(request)
        }

        if (path === `/api/participant/registration-groups/${groupId}/payment-status`) {
            statuses.push(request)
        }

        if (request.method() === 'POST' && /\/registrations$|\/payments$/.test(path)) {
            commands.push(request)
        }
    })
    return { reads, statuses, commands }
}

async function expectResult(page: Page, locale: Locale, status: string) {
    const labels = getMessages(locale)
    await expect(page).toHaveURL((url) => url.pathname === cabinetPath(locale), { timeout: 30_000 })
    const main = page.getByRole('main')
    await expect(main.getByText('cabinet@example.test', { exact: false }).first()).toBeVisible({
        timeout: 30_000,
    })
    await expect(main.getByText(status, { exact: true }).first()).toBeVisible()
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
    await expect(
        page.getByRole('link', { name: labels.paymentResult.open, exact: true }),
    ).toHaveCount(0)
}

async function refreshOnFocus(page: Page, locale: Locale) {
    await expect(
        page.getByRole('button', {
            name: getMessages(locale).cabinet.groupDetails.refresh,
            exact: true,
        }),
    ).toHaveCount(0)
    await expect(
        page.getByRole('button', { name: getMessages(locale).cabinet.retryRead, exact: true }),
    ).toHaveCount(0)
    let result: Response | undefined

    function received(response: Response) {
        if (new URL(response.url()).pathname === resource) {
            result = response
        }
    }

    page.on('response', received)

    try {
        await expect
            .poll(
                async () => {
                    if (result === undefined) {
                        await page.evaluate(() => globalThis.dispatchEvent(new Event('focus')))
                    }
                    return result?.status()
                },
                { timeout: 30_000 },
            )
            .toBe(200)
    } finally {
        page.off('response', received)
    }
}

test('Назад в браузере возвращает финальный результат в канонический кабинет', async ({
    context,
    page,
}) => {
    await setSession(context)
    const requests = capture(page)
    await page.goto(resultPath('ru'))
    await expectResult(page, 'ru', getMessages('ru').status.states.placeConfirmed)
    await refreshOnFocus(page, 'ru')
    expect(requests.reads).toHaveLength(1)
    await page.goto('/api/health')
    await page.goBack()
    await expectResult(page, 'ru', getMessages('ru').status.states.placeConfirmed)
    await refreshOnFocus(page, 'ru')
    expect(requests.reads.length).toBeGreaterThanOrEqual(2)
    expect(requests.commands).toEqual([])
    expect(requests.statuses).toEqual([])
})

// oxlint-disable-next-line vitest/prefer-each -- Playwright не предоставляет test.each.
for (const locale of ['ru', 'en'] as const) {
    test(`${locale}: вход после возврата сохраняет проверку ещё не применённой оплаты`, async ({
        page,
    }) => {
        const labels = getMessages(locale)
        const requests = capture(page)
        await page.goto(`${resultPath(locale)}?success=true`)
        await page
            .getByRole('textbox', { name: labels.auth.email })
            .fill('cabinet-result-pending@example.test')
        await page.getByRole('button', { name: labels.auth.sendCode }).click()
        await page.getByRole('textbox', { name: labels.auth.code }).fill('012345')
        await page.getByRole('button', { name: labels.auth.verifyCode }).click()
        await expectResult(page, locale, labels.status.states.bookingPending)
        await expect(page).toHaveURL(`${cabinetPath(locale)}?paymentReturn=1`)
        await expect(
            page.getByText(labels.paymentResult.waitingConfirmation, { exact: true }),
        ).toBeVisible()
        await expect.poll(() => requests.reads.length, { timeout: 5000 }).toBe(1)
        await expect(
            page.getByText(labels.status.states.placeConfirmed, { exact: true }),
        ).toHaveCount(0)
        expect(requests.commands).toEqual([])
    })

    test(`${locale}: вход по прямой ссылке без черновика и перезагрузка показывают ту же бесплатную заявку`, async ({
        page,
    }) => {
        const labels = getMessages(locale)
        const requests = capture(page)
        await page.goto(resultPath(locale))
        await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible({
            timeout: 30_000,
        })
        expect(requests.reads).toHaveLength(0)
        expect(
            await page.evaluate(
                (keys) => keys.map((key) => sessionStorage.getItem(key)),
                [participantOperationContextKey, paymentOperationContextKey],
            ),
        ).toEqual([null, null])
        await page.getByRole('textbox', { name: labels.auth.email }).fill('cabinet@example.test')
        await page.getByRole('button', { name: labels.auth.sendCode }).click()
        await page.getByRole('textbox', { name: labels.auth.code }).fill('012345')
        await page.getByRole('button', { name: labels.auth.verifyCode }).click()
        await expectResult(page, locale, labels.status.states.placeConfirmed)
        await refreshOnFocus(page, locale)
        expect(requests.reads).toHaveLength(1)
        expect(requests.reads[0]?.headers()['x-participant-owner-id']).toBe(
            '019b1000-0000-7000-8000-000000000001',
        )
        expect(requests.reads[0]?.headers().authorization).toBeUndefined()
        await page.reload()
        await expectResult(page, locale, labels.status.states.placeConfirmed)
        await refreshOnFocus(page, locale)
        expect(requests.reads).toHaveLength(2)
        expect(requests.commands).toEqual([])
        expect(requests.statuses).toEqual([])
        await expect(page.getByRole('timer')).toHaveCount(0)
    })

    test(`${locale}: возврат со шлюза игнорирует success и запрашивает серверный результат`, async ({
        context,
        page,
    }) => {
        await setSession(context, 'cabinet-result-pending')
        const labels = getMessages(locale)
        const requests = capture(page)
        const target = `${resultPath(locale)}?success=true&status=succeeded`
        await page.route('https://gateway.example.test/**', async (route) =>
            route.fulfill({
                contentType: 'text/html',
                body: `<a href="${baseURL}${target.replaceAll('&', '&amp;')}">Return to EventHub</a>`,
            }),
        )
        await page.goto('https://gateway.example.test/checkout')
        await page.getByRole('link', { name: 'Return to EventHub' }).click()
        await expectResult(page, locale, labels.status.states.bookingPending)
        await expect(page).toHaveURL(`${cabinetPath(locale)}?paymentReturn=1`)
        await expect(
            page.getByText(labels.paymentResult.waitingConfirmation, { exact: true }),
        ).toBeVisible()
        await expect(
            page.getByText(labels.status.states.placeConfirmed, { exact: true }),
        ).toHaveCount(0)
        await refreshOnFocus(page, locale)
        expect(new URL(requests.reads[0]!.url()).search).toBe(`?locale=${locale}`)
        await page.reload()
        await expectResult(page, locale, labels.status.states.bookingPending)
        expect(requests.commands).toEqual([])
        expect(requests.statuses).toEqual([])
    })

    test(`${locale}: кабинет содержит эквивалентный результат той же группы без команд и отдельной страницы`, async ({
        context,
        page,
    }) => {
        await setSession(context)
        const requests = capture(page)
        const labels = getMessages(locale)
        await page.goto(cabinetPath(locale))
        await expectResult(page, locale, labels.status.states.placeConfirmed)
        await refreshOnFocus(page, locale)
        expect(requests.reads).toHaveLength(1)
        expect(requests.commands).toEqual([])
        expect(requests.statuses).toEqual([])
        await expect(
            page.getByRole('link', { name: labels.paymentResult.openCheckout }),
        ).toHaveCount(0)
    })
}

test('истёкшая заявка использует статус серверной проекции кабинета', async ({ context, page }) => {
    await setSession(context, 'cabinet-result-expired')
    const requests = capture(page)
    const labels = getMessages('en')
    await page.goto(`${resultPath('en')}?success=true`)
    await expectResult(page, 'en', labels.status.states.bookingExpired)
    await expect(page.getByText(labels.status.states.bookingPending, { exact: true })).toHaveCount(
        0,
    )
    await expect(page.getByText(labels.status.states.placeConfirmed, { exact: true })).toHaveCount(
        0,
    )
    expect(requests.commands).toEqual([])
})

test('чужая заявка после смены сессии и неизвестный ID не раскрывают данные', async ({
    context,
    page,
}) => {
    await setSession(context)
    const requests = capture(page)
    const labels = getMessages('en')
    await page.goto(resultPath('en'))
    await expectResult(page, 'en', labels.status.states.placeConfirmed)
    await setSession(context, 'cabinet-result-owner-b')
    await page.reload()
    await expect(page.getByText(labels.cabinet.unavailable, { exact: true })).toBeVisible()
    const refusal = await page.request.get(`${resource}?locale=en`, {
        headers: { 'X-Participant-Owner-Id': '019b1000-0000-7000-8000-000000000002' },
    })
    expect(refusal.status()).toBe(404)
    expect(refusal.headers()['cache-control']).toContain('no-store')
    expect(await refusal.text()).not.toMatch(/SECRET|foreign@example.test|918273645|redirectUrl/)
    const main = page.getByRole('main')
    await expect(main).not.toContainText('cabinet@example.test')
    await expect(main).not.toContainText('SECRET')
    await expect(main.locator('article')).toHaveCount(0)
    await page.goto('/en/event-registrations/019b1000-0000-7000-8000-000000000099/result')
    await expect(page.getByText(labels.cabinet.unavailable, { exact: true })).toBeVisible()
    await expect(main.locator('article')).toHaveCount(0)
    expect(requests.commands).toEqual([])
})

test('401 при чтении требует повторного входа и сохраняет исходный groupId', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-result-read-expired')
    const requests = capture(page)
    const labels = getMessages('en')
    await page.goto(resultPath('en'))
    await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible({
        timeout: 30_000,
    })
    await expect(page.getByRole('main')).not.toContainText('cabinet@example.test')
    await page.getByRole('textbox', { name: labels.auth.email }).fill('cabinet@example.test')
    await page.getByRole('button', { name: labels.auth.sendCode }).click()
    await page.getByRole('textbox', { name: labels.auth.code }).fill('012345')
    await page.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expectResult(page, 'en', labels.status.states.placeConfirmed)
    expect(requests.commands).toEqual([])
})

test('ответ другого ресурса не подменяет начальный серверный результат groupId', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-result-mismatch')
    await page.goto(resultPath('en'))
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(
        getMessages('en').cabinet.failed,
        { timeout: 30_000 },
    )
    await expect(page.getByRole('main')).not.toContainText('cabinet@example.test')
})

test('возврат без префикса локали сохраняет groupId и выбирает язык', async ({ context, page }) => {
    await setSession(context)
    await context.addCookies([{ name: 'eventhub_locale', value: 'en', url: baseURL }])
    await page.goto(`/event-registrations/${groupId}/result?success=true`)
    await expect(page).toHaveURL(`${cabinetPath('en')}?paymentReturn=1`)
    await expectResult(page, 'en', getMessages('en').status.states.placeConfirmed)
})

import type { BrowserContext, Page, Request } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import {
    participantOperationContextKey,
    paymentOperationContextKey,
} from '#/modules/participant-session/operation-context'

// Явная фикстура API проверяет маршрут Next.js с общей сессией и generated SDK.
test.use({ baseURL: 'http://localhost:3101' })
test.setTimeout(90_000)

const groupId = '019b1000-0000-7000-8000-000000000004'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const resource = `/api/participant/registration-groups/${groupId}/payment-status`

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

function capture(page: Page) {
    const reads: Request[] = []
    const commands: Request[] = []
    page.on('request', (request) => {
        const path = new URL(request.url()).pathname

        if (path === resource && request.method() === 'GET') {
            reads.push(request)
        }

        if (request.method() === 'POST' && /\/registrations$|\/payments$/.test(path)) {
            commands.push(request)
        }
    })
    return { reads, commands }
}

async function expectResult(page: Page, locale: Locale, status: string) {
    const labels = getMessages(locale)
    await expect(
        page.getByRole('heading', { name: labels.paymentResult.title, exact: true }),
    ).toBeVisible()
    const seats = page.getByRole('region', { name: labels.registration.seatStatus })
    await expect(seats).toContainText(registrationId, { timeout: 30_000 })
    await expect(seats).toContainText(status)
    await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
}

test('Назад в браузере перечитывает финальный результат заявки', async ({ context, page }) => {
    await setSession(context)
    const requests = capture(page)
    const target = `/ru/registration-groups/${groupId}/result`
    await page.goto(target)
    await expectResult(page, 'ru', getMessages('ru').registration.confirmed)
    expect(requests.reads).toHaveLength(1)
    await page.goto('/api/health')
    await page.goBack()
    await expect(page).toHaveURL(target)
    await expectResult(page, 'ru', getMessages('ru').registration.confirmed)
    await expect.poll(() => requests.reads.length).toBe(2)
    expect(requests.commands).toEqual([])
})

// oxlint-disable-next-line vitest/prefer-each -- Playwright не предоставляет test.each.
for (const locale of ['ru', 'en'] as const) {
    test(`${locale}: вход по прямой ссылке без черновика и перезагрузка читают ту же бесплатную заявку`, async ({
        page,
    }) => {
        const labels = getMessages(locale)
        const requests = capture(page)
        const target = `/${locale}/registration-groups/${groupId}/result`
        await page.goto(target)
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
        await expectResult(page, locale, labels.registration.confirmed)
        await expect(page).toHaveURL(target)
        expect(requests.reads).toHaveLength(1)
        expect(requests.reads[0]?.headers()['x-participant-owner-id']).toBe(
            '019b1000-0000-7000-8000-000000000001',
        )
        expect(requests.reads[0]?.headers().authorization).toBeUndefined()
        await page.reload()
        await expectResult(page, locale, labels.registration.confirmed)
        expect(requests.reads).toHaveLength(2)
        expect(requests.commands).toEqual([])
        await expect(page.getByRole('timer')).toHaveCount(0)
    })

    test(`${locale}: возврат со шлюза игнорирует success и запрашивает серверный результат`, async ({
        context,
        page,
    }) => {
        await setSession(context, 'cabinet-result-pending')
        const labels = getMessages(locale)
        const requests = capture(page)
        const target = `/${locale}/registration-groups/${groupId}/result?success=true&status=succeeded`
        await page.route('https://gateway.example.test/**', async (route) =>
            route.fulfill({
                contentType: 'text/html',
                body: `<a href="http://localhost:3101${target.replaceAll('&', '&amp;')}">Return to EventHub</a>`,
            }),
        )
        await page.goto('https://gateway.example.test/checkout')
        await page.getByRole('link', { name: 'Return to EventHub' }).click()
        await expectResult(page, locale, labels.registration.pendingPayment)
        await expect(page.getByText(labels.registration.confirmed, { exact: true })).toHaveCount(0)
        expect(requests.reads).toHaveLength(1)
        expect(new URL(requests.reads[0]!.url()).search).toBe('')
        await page.reload()
        await expectResult(page, locale, labels.registration.pendingPayment)
        expect(requests.reads).toHaveLength(2)
        expect(requests.commands).toEqual([])
    })

    test(`${locale}: кабинет открывает общий result той же группы без команд`, async ({
        context,
        page,
    }) => {
        await setSession(context)
        const requests = capture(page)
        const labels = getMessages(locale)
        await page.goto(`/${locale}/cabinet/registration-groups/${groupId}`)
        const link = page.getByRole('link', { name: labels.paymentResult.open, exact: true })
        await expect(link).toHaveAttribute(
            'href',
            `/${locale}/registration-groups/${groupId}/result`,
            { timeout: 30_000 },
        )
        expect(requests.reads).toHaveLength(0)
        await link.click()
        await expectResult(page, locale, labels.registration.confirmed)
        expect(requests.reads).toHaveLength(1)
        expect(requests.commands).toEqual([])
        await expect(
            page.getByRole('link', { name: labels.paymentResult.openCheckout }),
        ).toHaveCount(0)
        await expect(
            page
                .getByRole('region', { name: labels.registration.seatStatus })
                .getByText('Cabinet participant', { exact: true }),
        ).toBeVisible()
    })
}

test('истёкшая заявка использует effectiveStatus API, даже если сохранённое место pending_payment', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-result-expired')
    const requests = capture(page)
    const labels = getMessages('en')
    await page.goto(`/en/registration-groups/${groupId}/result?success=true`)
    await expectResult(page, 'en', labels.registration.reservationExpired)
    await expect(page.getByText(labels.registration.pendingPayment, { exact: true })).toHaveCount(0)
    expect(requests.commands).toEqual([])
})

test('чужая заявка после смены сессии и неизвестный ID не раскрывают данные', async ({
    context,
    page,
}) => {
    await setSession(context)
    const requests = capture(page)
    const labels = getMessages('en')
    await page.goto(`/en/registration-groups/${groupId}/result`)
    await expectResult(page, 'en', labels.registration.confirmed)
    await setSession(context, 'cabinet-owner-b')
    const denied = page.waitForResponse((response) => response.url().endsWith(resource))
    await page.reload()
    await expect(page.getByText(labels.paymentResult.unavailable, { exact: true })).toBeVisible()
    const response = await denied
    expect(response.status()).toBe(404)
    expect(response.headers()['cache-control']).toContain('no-store')
    const refusal = await page.request.get(resource, {
        headers: { 'X-Participant-Owner-Id': '019b1000-0000-7000-8000-000000000002' },
    })
    expect(refusal.status()).toBe(404)
    expect(await refusal.text()).not.toMatch(/SECRET|foreign@example.test|918273645|redirectUrl/)
    const main = page.getByRole('main')
    await expect(main).not.toContainText(registrationId)
    await expect(main).not.toContainText('SECRET')
    await expect(main.getByRole('link', { name: labels.paymentResult.openCheckout })).toHaveCount(0)
    await page.goto('/en/registration-groups/019b1000-0000-7000-8000-000000000099/result')
    await expect(page.getByText(labels.paymentResult.unavailable, { exact: true })).toBeVisible()
    await expect(main).not.toContainText(registrationId)
    expect(requests.commands).toEqual([])
})

test('401 при чтении требует повторного входа и повторно читает исходный groupId', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-result-read-expired')
    const requests = capture(page)
    const labels = getMessages('en')
    const target = `/en/registration-groups/${groupId}/result`
    await page.goto(target)
    await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible({
        timeout: 30_000,
    })
    await expect(page.getByRole('main')).not.toContainText(registrationId)
    await page.getByRole('textbox', { name: labels.auth.email }).fill('cabinet@example.test')
    await page.getByRole('button', { name: labels.auth.sendCode }).click()
    await page.getByRole('textbox', { name: labels.auth.code }).fill('012345')
    await page.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expectResult(page, 'en', labels.registration.confirmed)
    await expect(page).toHaveURL(target)
    expect(requests.reads).toHaveLength(2)
    expect(requests.commands).toEqual([])
})

test('ответ другого ресурса не подменяет результат исходного groupId', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-result-mismatch')
    const labels = getMessages('en')
    await page.goto(`/en/registration-groups/${groupId}/result`)
    await expect(page.getByRole('main').getByRole('alert')).toHaveText(labels.paymentResult.failed)
    await expect(page.getByRole('main')).not.toContainText(registrationId)
})

test('возврат без префикса локали сохраняет groupId и выбирает язык', async ({ context, page }) => {
    await setSession(context)
    await context.addCookies([
        { name: 'eventhub_locale', value: 'en', url: 'http://localhost:3101' },
    ])
    await page.goto(`/registration-groups/${groupId}/result?success=true`)
    await expect(page).toHaveURL(`/en/registration-groups/${groupId}/result?success=true`)
    await expectResult(page, 'en', getMessages('en').registration.confirmed)
})

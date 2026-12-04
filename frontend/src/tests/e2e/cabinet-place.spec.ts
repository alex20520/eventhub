import type { BrowserContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const baseURL = process.env.CABINET_PLACE_BASE_URL ?? 'http://localhost:3101'

test.use({ baseURL })

const groupId = '019b1000-0000-7000-8000-000000000004'

async function setSession(context: BrowserContext, token: string) {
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

function placeScenarios(locale: 'en' | 'ru') {
    test(`отмена из шапки открывает диалог и возвращает фокус: ${locale}`, async ({
        context,
        page,
    }) => {
        const labels = getMessages(locale).cabinet
        let fastRefresh = false
        let serverRefreshCompleted = false
        page.on('console', (message) => {
            if (message.text().includes('[Fast Refresh]')) {
                fastRefresh = true
            }
        })
        page.on('requestfinished', (request) => {
            if (new URL(request.url()).searchParams.has('_rsc')) {
                serverRefreshCompleted = true
            }
        })
        await setSession(context, 'cabinet-place-free')
        await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)

        const trigger = page
            .getByRole('main')
            .locator('header')
            .getByRole('button', { name: labels.cancellationPreview.open, exact: true })
        await expect(trigger).toBeVisible()

        // Холодная dev-сборка может завершать замену RSC после загрузки документа.
        if (
            fastRefresh &&
            (process.env.PLAYWRIGHT_SERVER_MODE ??
                (process.env.CI === 'true' ? 'standalone' : 'development')) === 'development'
        ) {
            await expect.poll(() => serverRefreshCompleted).toBe(true)
            await page.evaluate(
                async () =>
                    new Promise<void>((resolve) => {
                        requestAnimationFrame(() => {
                            requestAnimationFrame(() => resolve())
                        })
                    }),
            )
        }

        await trigger.click()
        const dialog = page.getByRole('dialog', { name: labels.cancellationPreview.title })
        await expect(dialog).toBeVisible()
        await expect(dialog).toContainText('Cabinet participant', { timeout: 15_000 })
        await dialog
            .getByRole('button', { name: labels.cancellationPreview.keep, exact: true })
            .last()
            .click()
        await expect(dialog).toHaveCount(0)
        await expect(trigger).toBeFocused()
    })

    test(`показывает состояния места и перечитывает только его детали: ${locale}`, async ({
        context,
        page,
    }, testInfo) => {
        test.setTimeout(60_000)
        const labels = getMessages(locale)
        await page.setViewportSize(
            locale === 'ru' ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
        )
        await page.emulateMedia({
            colorScheme: locale === 'ru' ? 'dark' : 'light',
            reducedMotion: 'reduce',
        })
        await setSession(context, 'cabinet-place-free')
        const reads: string[] = []
        const mutations: string[] = []
        page.on('request', (request) => {
            const path = new URL(request.url()).pathname

            if (
                path.startsWith('/api/participant/') ||
                path === `/${locale}/cabinet/event-registrations/${groupId}`
            ) {
                if (request.method() === 'GET') {
                    reads.push(path)
                } else {
                    mutations.push(path)
                }
            }
        })
        await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
        const main = page.getByRole('main')
        const place = main.getByRole('region', { name: labels.status.place, exact: true })
        const payment = main.getByRole('region', { name: labels.status.payment, exact: true })
        const refund = main.getByRole('region', { name: labels.cabinet.place.refund, exact: true })
        await expect(place).toContainText(labels.status.states.placeConfirmed)
        await expect(page.locator('html')).toHaveAttribute(
            'data-theme',
            locale === 'ru' ? 'dark' : 'light',
        )
        await expect(payment).toContainText(labels.cabinet.place.paymentNotRequired)
        await expect(main.getByRole('heading', { level: 1 })).toHaveText(
            locale === 'ru' ? 'Событие кабинета' : 'Cabinet event',
        )
        await expect(
            main.getByRole('heading', { name: labels.cabinet.placeRecord.details }),
        ).toBeVisible()
        const history = main.getByRole('region', { name: labels.cabinet.placeRecord.history })
        await expect(history).toHaveCount(0)
        await expect(
            main.getByRole('region', { name: labels.cabinet.placeRecord.details }),
        ).toContainText(groupId)
        await expect(refund).toHaveCount(0)
        await expect(
            main.getByRole('link', { name: labels.cabinet.title, exact: true }),
        ).toHaveAttribute('href', `/${locale}/cabinet`)
        await expect(main.getByText('cabinet@example.test', { exact: true })).toBeVisible()
        await expect(main.locator('a[href*="registration-groups"]')).toHaveCount(0)
        await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)

        const cases = [
            [
                'cabinet-place-processing',
                labels.status.states.bookingPending,
                labels.status.states.bookingProcessing,
            ],
            [
                'cabinet-place-expired',
                labels.status.states.bookingExpired,
                labels.status.states.bookingProcessing,
            ],
            [
                'cabinet-place-confirmed',
                labels.status.states.placeConfirmed,
                labels.status.states.paymentPaid,
            ],
            [
                'cabinet-place-refund-failed',
                labels.status.states.bookingCancelled,
                labels.status.states.paymentPaid,
            ],
        ] as const

        for (const [token, seatLabel, paymentLabel] of cases) {
            await setSession(context, token)
            await page.evaluate(() => globalThis.dispatchEvent(new Event('focus')))
            await expect(place).toContainText(seatLabel)
            await expect(payment).toContainText(paymentLabel)
        }

        await expect(refund).toContainText(labels.cabinet.place.refundFailed)
        await expect(refund).toContainText(labels.cabinet.place.refundPayer)
        await expect(
            main.getByRole('button', { name: labels.cabinet.place.refresh, exact: true }),
        ).toHaveCount(0)
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= globalThis.innerWidth,
            ),
        ).toBe(true)
        expect(
            reads.filter((path) => path.includes('/event-registrations/')).length,
        ).toBeGreaterThanOrEqual(4)
        expect(
            reads
                .filter((path) => path.includes('/event-registrations/'))
                .every((path) => path.endsWith(groupId)),
        ).toBe(true)
        expect(reads.some((path) => path.includes('registration-groups'))).toBe(false)
        expect(mutations).toEqual([])
        await page.evaluate(() => globalThis.scrollTo(0, 0))
        await page.screenshot({
            path: testInfo.outputPath(`cabinet-place-${locale}.png`),
            fullPage: true,
        })
    })
}

placeScenarios('ru')
placeScenarios('en')

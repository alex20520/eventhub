import type { BrowserContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101' })

const registrationId = '019b1000-0000-7000-8000-000000000003'

async function setSession(context: BrowserContext, token: string) {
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

function placeScenarios(locale: 'en' | 'ru') {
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

            if (path.startsWith('/api/participant/')) {
                if (request.method() === 'GET') {
                    reads.push(path)
                } else {
                    mutations.push(path)
                }
            }
        })
        await page.goto(`/${locale}/cabinet/registrations/${registrationId}`)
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
            await main
                .getByRole('button', { name: labels.cabinet.place.refresh, exact: true })
                .click()
            await expect(place).toContainText(seatLabel)
            await expect(payment).toContainText(paymentLabel)
        }

        await expect(refund).toContainText(labels.cabinet.place.refundFailed)
        await expect(refund).toContainText(labels.cabinet.place.refundPayer)
        await expect(
            main.getByRole('button', { name: labels.cabinet.place.refresh, exact: true }),
        ).toBeFocused()
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= globalThis.innerWidth,
            ),
        ).toBe(true)
        expect(reads.filter((path) => path.includes('/registrations/'))).toEqual(
            Array.from({ length: 4 }, () => `/api/participant/registrations/${registrationId}`),
        )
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

import type { BrowserContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101' })

const groupId = '019b1000-0000-7000-8000-000000000004'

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

function groupScenarios(locale: 'en' | 'ru') {
    const labels = getMessages(locale)

    test(`автор без своего места открывает бесплатную и оплаченную группу: ${locale}`, async ({
        context,
        page,
    }, testInfo) => {
        test.setTimeout(60_000)
        const mutations: string[] = []
        const groupReads: string[] = []
        page.on('request', (request) => {
            const url = new URL(request.url())

            if (request.method() !== 'GET') {
                mutations.push(`${request.method()} ${url.pathname}`)
            }

            if (url.pathname.includes('event-registrations')) {
                groupReads.push(url.pathname)
            }
        })
        await page.setViewportSize(
            locale === 'ru' ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
        )
        await page.emulateMedia({
            colorScheme: locale === 'ru' ? 'dark' : 'light',
            reducedMotion: 'reduce',
        })
        await setSession(context, 'cabinet-group-free')
        await page.goto(`/${locale}/cabinet`)
        const wholeGroupLink = page
            .getByRole('main')
            .getByRole('link', { name: labels.cabinet.paymentsAndRefunds, exact: true })
        await expect(wholeGroupLink).toBeVisible()
        expect(groupReads).toEqual([])
        await wholeGroupLink.click()
        await expect(page).toHaveURL(`/${locale}/cabinet/event-registrations/${groupId}`)
        const main = page.getByRole('main')
        await expect(
            main
                .getByRole('table', { name: labels.cabinet.groupDetails.participants })
                .locator('tbody'),
        ).toHaveCount(2)
        await expect(main.getByRole('rowgroup', { name: 'Colleague Alpha' })).toContainText(
            'colleague-a@example.test',
        )
        await expect(main.getByRole('rowgroup', { name: 'Colleague Beta' })).toContainText(
            'colleague-b@example.test',
        )
        await expect(
            main.getByRole('table').getByText('cabinet@example.test', { exact: true }),
        ).toHaveCount(0)
        await expect(main.locator('a[href*="checkout"]')).toHaveCount(0)
        await page.screenshot({
            path: testInfo.outputPath(`cabinet-group-free-${locale}.png`),
            fullPage: true,
        })

        await setSession(context, 'cabinet-group-paid')
        const response = await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
        const first = main.getByRole('rowgroup', { name: 'Colleague Alpha' })
        const second = main.getByRole('rowgroup', { name: 'Colleague Beta' })
        await expect(first).toContainText(labels.status.states.placeConfirmed)
        await expect(second).toContainText(labels.status.states.bookingCancelled)
        const finances = main.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
        await expect(finances).toContainText(labels.status.states.paymentPaid)
        await expect(finances).toContainText(labels.cabinet.place.refundFailed)
        await expect(
            finances.getByText(labels.status.states.paymentPaid, { exact: true }),
        ).toHaveCount(1)
        await expect(
            main.getByRole('region', { name: labels.cabinet.placeRecord.details }),
        ).toContainText(groupId)
        await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', /noindex/)
        expect(response?.headers()['cache-control']).toContain('no-store')
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= globalThis.innerWidth,
            ),
        ).toBe(true)
        await page.screenshot({
            path: testInfo.outputPath(`cabinet-group-paid-${locale}.png`),
            fullPage: true,
        })
        await page.reload()
        await expect(page).toHaveURL(`/${locale}/cabinet/event-registrations/${groupId}`)
        await expect(
            main.getByText('colleague-b@example.test', { exact: true }).filter({ visible: true }),
        ).toBeVisible()
        expect(groupReads.length).toBeGreaterThan(0)
        expect(mutations).toEqual([])
    })

    test(`коллега получает своё место, приватная полная группа и чужой ID недоступны: ${locale}`, async ({
        context,
        page,
    }) => {
        await setSession(context, 'cabinet-group-member')
        const groupReads: string[] = []
        page.on('request', (request) => {
            if (request.url().includes('registration-groups')) {
                groupReads.push(request.url())
            }
        })
        await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
        const main = page.getByRole('main')
        await expect(main.getByText('cabinet@example.test', { exact: true })).toBeVisible()
        await expect(
            main.getByRole('link', { name: labels.cabinet.wholeGroup, exact: true }),
        ).toHaveCount(0)
        expect(groupReads).toEqual([])

        const privateGroup = await page.request.get(
            `/api/participant/registration-groups/${groupId}?locale=${locale}`,
            { headers: { 'x-participant-owner-id': '019b1000-0000-7000-8000-000000000001' } },
        )
        expect(privateGroup.status()).toBe(404)

        for (const id of ['019b1000-0000-7000-8000-000000000099', 'invalid-id']) {
            const response = await page.goto(`/${locale}/cabinet/event-registrations/${id}`)
            await expect(main.getByText(labels.cabinet.unavailable, { exact: true })).toBeVisible()
            await expect(main.getByRole('table')).toHaveCount(0)
            await expect(
                main.getByRole('link', { name: labels.cabinet.title, exact: true }),
            ).toBeVisible()
            expect(await response?.text()).not.toMatch(
                /SECRET|foreign@example.test|colleague-[ab]@example.test/,
            )
        }
    })
}

groupScenarios('ru')
groupScenarios('en')

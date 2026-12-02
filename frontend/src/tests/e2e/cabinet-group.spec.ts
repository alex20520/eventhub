import type { BrowserContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.use({ baseURL: 'http://localhost:3101' })

const registrationId = '019b1000-0000-7000-8000-000000000003'
const colleagueId = '019b1000-0000-7000-8000-000000000005'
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

            if (url.pathname.includes('registration-groups')) {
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
            .getByRole('link', { name: labels.cabinet.wholeGroup, exact: true })
        await expect(wholeGroupLink).toBeVisible()
        expect(groupReads).toEqual([])
        await wholeGroupLink.click()
        await expect(page).toHaveURL(`/${locale}/cabinet/registration-groups/${groupId}`)
        const main = page.getByRole('main')
        await expect(
            main
                .getByRole('list', { name: labels.cabinet.groupDetails.participants })
                .getByRole('listitem'),
        ).toHaveCount(2)
        await expect(main.getByRole('article', { name: 'Colleague Alpha' })).toContainText(
            'colleague-a@example.test',
        )
        await expect(main.getByRole('article', { name: 'Colleague Beta' })).toContainText(
            'colleague-b@example.test',
        )
        await expect(
            main.getByRole('region', { name: labels.status.payment, exact: true }),
        ).toHaveText([
            `${labels.status.payment}${labels.cabinet.place.paymentNotRequired}`,
            `${labels.status.payment}${labels.cabinet.place.paymentNotRequired}`,
        ])
        await expect(main.getByText('cabinet@example.test', { exact: true })).toHaveCount(0)
        await expect(main.locator('a[href*="checkout"]')).toHaveCount(0)
        await page.screenshot({
            path: testInfo.outputPath(`cabinet-group-free-${locale}.png`),
            fullPage: true,
        })

        await setSession(context, 'cabinet-group-paid')
        const response = await page.goto(`/${locale}/cabinet/registration-groups/${groupId}`)
        const first = main.getByRole('article', { name: 'Colleague Alpha' })
        const second = main.getByRole('article', { name: 'Colleague Beta' })
        await expect(
            first.getByRole('region', { name: labels.status.place, exact: true }),
        ).toContainText(labels.status.states.placeConfirmed)
        await expect(
            first.getByRole('region', { name: labels.status.payment, exact: true }),
        ).toContainText(labels.status.states.paymentPaid)
        await expect(
            second.getByRole('region', { name: labels.status.place, exact: true }),
        ).toContainText(labels.status.states.bookingCancelled)
        await expect(
            second.getByRole('region', { name: labels.cabinet.place.refund, exact: true }),
        ).toContainText(labels.cabinet.place.refundFailed)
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
        await second
            .getByRole('link', { name: `${labels.cabinet.viewDetails}: Colleague Beta` })
            .click()
        await expect(page).toHaveURL(`/${locale}/cabinet/registrations/${colleagueId}`)
        await expect(
            main.getByText('colleague-b@example.test', { exact: true }).filter({ visible: true }),
        ).toBeVisible()
        await expect(
            main.getByRole('link', { name: labels.cabinet.wholeGroup, exact: true }),
        ).toHaveAttribute('href', `/${locale}/cabinet/registration-groups/${groupId}`)
        expect(groupReads.length).toBeGreaterThan(0)
        expect(mutations).toEqual([])
    })

    test(`коллега не получает ссылку и при прямом URL видит одинаковый отказ: ${locale}`, async ({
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
        await page.goto(`/${locale}/cabinet/registrations/${registrationId}`)
        const main = page.getByRole('main')
        await expect(main.getByText('cabinet@example.test', { exact: true })).toBeVisible()
        await expect(
            main.getByRole('link', { name: labels.cabinet.wholeGroup, exact: true }),
        ).toHaveCount(0)
        expect(groupReads).toEqual([])

        for (const id of [groupId, '019b1000-0000-7000-8000-000000000099']) {
            const response = await page.goto(`/${locale}/cabinet/registration-groups/${id}`)
            await expect(main.getByRole('status')).toHaveText(labels.cabinet.unavailable)
            await expect(main.getByRole('article')).toHaveCount(0)
            await expect(main.getByRole('link', { name: labels.cabinet.back })).toBeVisible()
            expect(await response?.text()).not.toMatch(
                /SECRET|foreign@example.test|colleague-[ab]@example.test/,
            )
        }
    })
}

groupScenarios('ru')
groupScenarios('en')

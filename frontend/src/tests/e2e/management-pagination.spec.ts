import type { Locator, Page } from '@playwright/test'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import { participantHref } from '#/modules/management/participant-query'

/* oxlint-disable vitest/prefer-each -- Playwright не предоставляет test.each. */

const baseURL = 'http://localhost:3101'
const fixtureURL = 'http://127.0.0.1:4101/fixtures/management-routes'
test.use({ baseURL })

function pageName(locale: Locale, value: number) {
    return getMessages(locale)
        .cabinet.pagePosition.replace('{page}', String(value))
        .replace('{pages}', '4')
}

async function expectPage(pagination: Locator, locale: Locale, value: number) {
    await expect(pagination.getByRole('link', { name: pageName(locale, value) })).toHaveAttribute(
        'aria-current',
        'page',
    )
    await expect(pagination).toHaveAttribute('data-slot', 'pagination')
    await expect(pagination.locator('[data-slot="pagination-content"]')).toBeVisible()
}

async function expectEvent(page: Page, locale: Locale, value: number) {
    const title = locale === 'ru' ? 'Рабочее событие' : 'Management event'
    await expect(
        page.getByRole('main').getByText(`${title} · ${value}`, { exact: true }),
    ).toBeVisible()
}

for (const locale of ['ru', 'en'] as const) {
    for (const scope of ['admin', 'organizer'] as const) {
        test(`общая пагинация мероприятий и участников: ${scope} ${locale}`, async ({
            context,
            page,
            request,
        }, testInfo) => {
            test.setTimeout(120_000)
            const token = `cabinet-routes-${crypto.randomUUID()}`
            const fixture = `${fixtureURL}/${token}`
            const setup = await request.put(fixture, { data: { role: scope, totalItems: 61 } })
            expect(setup.status()).toBe(204)
            await context.addCookies([
                {
                    name: 'eventhub-participant-session',
                    value: token,
                    url: baseURL,
                    httpOnly: true,
                },
            ])
            const labels = getMessages(locale).management
            const events = page.getByRole('navigation', { name: labels.pagination, exact: true })
            const participants = page.getByRole('navigation', {
                name: labels.participantPagination,
            })
            const base = `/${locale}/${scope}`

            try {
                const response = await page.goto(base)
                expect(await response?.text()).toContain('management-events')
                expect(response?.headers()['cache-control']).toContain('no-store')
                await expectEvent(page, locale, 1)
                await expectPage(events, locale, 1)
                await expect(
                    page.getByRole('main').getByText(`${labels.totalEvents}: 61`),
                ).toBeVisible()
                await events.getByRole('link', { name: pageName(locale, 3) }).click()
                await expect(page).toHaveURL(`${baseURL}${base}?page=3`)
                await expectEvent(page, locale, 3)
                await expectPage(events, locale, 3)
                await events.screenshot({ path: testInfo.outputPath('events-pagination.png') })
                await events.getByRole('link', { name: labels.previous, exact: true }).click()
                await expectEvent(page, locale, 2)
                await expectPage(events, locale, 2)
                await page.goBack()
                await expectEvent(page, locale, 3)
                await expectPage(events, locale, 3)
                await events.getByRole('link', { name: pageName(locale, 1) }).click()
                await expect(page).toHaveURL(`${baseURL}${base}`)

                const status = 'confirmed,expired'
                const participantUrl = (value: number) =>
                    participantHref(scope, locale, 'cabinet-event', value, status)
                await page.goto(participantUrl(2))
                await expectPage(participants, locale, 2)
                await expect(
                    page.getByText('Management participant · 2', { exact: true }),
                ).toBeVisible()
                const statusInput = page.getByRole('combobox', { name: labels.statusLabel })
                await page
                    .getByRole('button', {
                        name: labels.removeStatus.replace('{status}', labels.statuses.expired),
                    })
                    .click()
                await expect(page).toHaveURL(
                    `${baseURL}${participantHref(scope, locale, 'cabinet-event', 1, 'confirmed')}`,
                )
                await expectPage(participants, locale, 1)
                await page.goBack()
                await expect(page).toHaveURL(`${baseURL}${participantUrl(2)}`)
                await expectPage(participants, locale, 2)
                await expect(
                    page.getByRole('button', {
                        name: labels.removeStatus.replace('{status}', labels.statuses.expired),
                    }),
                ).toBeVisible()
                await statusInput.focus()
                await page.keyboard.press('ArrowDown')
                await expect(page.getByRole('listbox')).toBeVisible()
                await page.keyboard.press('Escape')
                await expect(statusInput).toBeFocused()
                let serverNavigations = 0
                page.on('request', (read) => {
                    if (
                        read.isNavigationRequest() ||
                        new URL(read.url()).searchParams.has('_rsc')
                    ) {
                        serverNavigations += 1
                    }
                })
                await participants.getByRole('link', { name: pageName(locale, 4) }).click()
                await expect(page).toHaveURL(`${baseURL}${participantUrl(4)}`)
                await expectPage(participants, locale, 4)
                await participants.screenshot({
                    path: testInfo.outputPath('participants-pagination.png'),
                })
                await expect(
                    page.getByText('Management participant · 4', { exact: true }),
                ).toBeVisible()
                await participants.getByRole('link', { name: labels.previous, exact: true }).click()
                await expect(page).toHaveURL(`${baseURL}${participantUrl(3)}`)
                await expectPage(participants, locale, 3)
                await expect(
                    page.getByText('Management participant · 3', { exact: true }),
                ).toBeVisible()
                await page.goBack()
                await expectPage(participants, locale, 4)
                await expect(
                    page.getByText('Management participant · 4', { exact: true }),
                ).toBeVisible()
                await participants.getByRole('link', { name: pageName(locale, 1) }).click()
                await expect(page).toHaveURL(`${baseURL}${participantUrl(1)}`)
                await expectPage(participants, locale, 1)
                await expect(
                    page.getByText('Management participant · 1', { exact: true }),
                ).toBeVisible()
                await expect(
                    page.getByText(
                        labels.shownParticipants
                            .replace('{from}', '1')
                            .replace('{to}', '1')
                            .replace('{total}', '61'),
                        { exact: true },
                    ),
                ).toBeVisible()
                expect(serverNavigations).toBe(0)
                await page.reload()
                await expectPage(participants, locale, 1)
                await expect(
                    page.getByText('Management participant · 1', { exact: true }),
                ).toBeVisible()
            } finally {
                await request.delete(fixture)
            }
        })
    }
}

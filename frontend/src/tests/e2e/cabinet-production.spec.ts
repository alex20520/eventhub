import { execFileSync } from 'node:child_process'
import { randomUUID } from 'node:crypto'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

import { login } from '../registration-real/cabinet'

const certificatePin = process.env.REAL_CABINET_TEST_CERT_SPKI
test.use({
    launchOptions: {
        args:
            certificatePin !== undefined
                ? [`--ignore-certificate-errors-spki-list=${certificatePin}`]
                : [],
    },
})

test('standalone cabinet preserves event changes in RU and EN and revokes access on logout', async ({
    context,
    page,
}) => {
    test.setTimeout(150_000)
    const container = process.env.REAL_CABINET_API_CONTAINER

    if (container === undefined) {
        throw new Error('Укажите контейнер Symfony тестового стенда для импорта события')
    }

    const event = `cabinet-accept-${randomUUID()}`
    const title = `Cabinet acceptance ${event}`
    const original = new Date(Date.now() + 30 * 86_400_000).toISOString().replace(/\.\d{3}Z$/, 'Z')
    const moved = new Date(Date.parse(original) + 86_400_000)
        .toISOString()
        .replace(/\.\d{3}Z$/, 'Z')

    const importEvent = (version: number, start: string, operation = '') => {
        const output = execFileSync(
            'docker',
            [
                'exec',
                '-i',
                container,
                'php',
                'tests/Fixtures/orm-concurrent-import.php',
                event,
                title,
                String(version),
                start,
                'Europe/Moscow',
                operation,
            ],
            { input: 'GO\n', encoding: 'utf8' },
        )
        expect(output).toContain('Imported: 1')
    }

    importEvent(1, original)
    const email = `production-${randomUUID()}@example.test`
    const en = getMessages('en')
    await login(page, `/en/events/${event}/registration`, email)
    const form = page.getByRole('form', { name: en.registration.title })
    await form
        .getByRole('textbox', { name: en.registration.name, exact: true })
        .fill('Cabinet Participant')
    await form.getByRole('button', { name: en.registration.freeAction }).click()
    await expect(page).toHaveURL(/\/cabinet\/event-registrations\/[^/]+$/)
    const path = new URL(page.url()).pathname.slice(3)
    const cookieName = 'eventhub-participant-session'
    const cookies = await context.cookies()
    const session = cookies.find((cookie) => cookie.name === cookieName)
    expect(session?.httpOnly).toBe(true)
    expect(session?.secure).toBe(true)
    expect(session?.sameSite).toBe('Lax')
    expect(session?.path).toBe('/')

    importEvent(2, moved)
    importEvent(3, moved, 'unpublish')

    for (const locale of ['ru', 'en'] as const) {
        const labels = getMessages(locale)
        const response = await page.goto(`/${locale}${path}`)
        expect(response?.headers()['cache-control']).toContain('no-store')
        await expect(page.locator('meta[name=robots]').first()).toHaveAttribute(
            'content',
            /noindex/,
        )
        await expect(page.locator('html')).toHaveAttribute('lang', locale)
        const main = page.getByRole('main')
        await expect(main).toContainText(email)
        await expect(main).toContainText(labels.cabinet.eventDetails.unpublishedText)
        const dates = main
            .getByRole('region', { name: labels.cabinet.reschedule.title })
            .locator('time')
        await expect(dates).toHaveCount(2)
        const displayed = await dates.evaluateAll((items) =>
            items.map((item) => Date.parse(item.getAttribute('datetime') ?? '')),
        )
        expect(displayed).toEqual([original, moved].map((value) => Date.parse(value)))
    }

    await page.goto('/en/cabinet')
    await page.getByRole('button', { name: en.shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: en.auth.signOut }).click()
    await expect
        .poll(async () => {
            const current = await context.cookies()
            return current.some((cookie) => cookie.name === cookieName)
        })
        .toBe(false)
    await page.goBack()
    await expect(page.getByRole('textbox', { name: en.auth.email })).toBeVisible()
    await expect(page.getByRole('main')).not.toContainText(email)
    await page.goto(`/en${path}`)
    await expect(page.getByRole('textbox', { name: en.auth.email })).toBeVisible()
    await expect(page.getByRole('main')).not.toContainText(email)
})

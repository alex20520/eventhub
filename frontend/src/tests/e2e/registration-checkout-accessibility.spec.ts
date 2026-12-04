import type { Locator, Page } from '@playwright/test'

import { randomUUID } from 'node:crypto'

import { expect, test } from '@playwright/test'
import { zMyRegistrationGroupResponse } from '@repo/api/schemas'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { checkoutSnapshotSchema } from '#/modules/registration/checkout-snapshot'

import { readLoginCode } from '../registration-real/login-code'

async function tabTo(page: Page, target: Locator) {
    await expect(target).toBeVisible({ timeout: 45_000 })
    await expect(target).toBeEnabled({ timeout: 45_000 })

    for (let count = 0; count < 40; count++) {
        if (await target.evaluate((element) => element === document.activeElement)) {
            return
        }

        await page.keyboard.press('Tab')
    }

    await expect(target).toBeFocused()
}

// oxlint-disable-next-line vitest/prefer-each -- Playwright не предоставляет test.each.
for (const locale of ['ru', 'en'] as const) {
    const paid = locale === 'en'
    test(`реальная запись и результат оплаты: ${locale}`, async ({ page }) => {
        test.setTimeout(150_000)
        const eventId = paid ? process.env.REAL_PAID_EVENT_ID : process.env.REAL_FREE_EVENT_ID

        if (eventId === undefined || process.env.REAL_REGISTRATION_MAILPIT_URL === undefined) {
            throw new Error('Для приёмки нужны ID доступных событий и URL тестового Mailpit')
        }

        const labels = getMessages(locale)
        const email = `accept-${randomUUID()}@example.test`
        const name = 'Acceptance Participant'

        if (paid) {
            await page.setViewportSize({ width: 375, height: 812 })
        }

        await page.goto(`/${locale}/events/${eventId}/registration`)
        const address = page.getByRole('textbox', { name: labels.auth.email, exact: true })
        await tabTo(page, address)
        await page.keyboard.press('Enter')
        await expect(address).toHaveAccessibleDescription(labels.auth.emailRequired)
        await expect(address).toBeFocused()
        await page.keyboard.insertText(email)
        await page.keyboard.press('Enter')
        const code = page.getByRole('textbox', { name: labels.auth.code })
        await tabTo(page, code)
        await page.keyboard.insertText(await readLoginCode(page, email))
        await page.keyboard.press('Enter')
        const form = page.getByRole('form', { name: labels.registration.title })
        await expect(form).toBeVisible()

        if (paid) {
            await form.getByText(labels.registration.group, { exact: true }).click()
            await expect(
                form.getByRole('radio', { name: labels.registration.group, exact: true }),
            ).toBeChecked()
        }

        const names = form.getByRole('textbox', { name: labels.registration.name, exact: true })
        const emails = form.getByRole('textbox', { name: labels.registration.email, exact: true })
        await tabTo(page, names.first())
        await page.keyboard.insertText(name)

        if (paid) {
            await emails.first().fill(email)
            await form.getByRole('button', { name: labels.registration.add }).click()
            await names.nth(1).fill('Cancelled Colleague')
            await emails.nth(1).fill(`cancel-${email}`)
        } else {
            await expect(emails.first()).toHaveValue(email)
        }

        await tabTo(
            page,
            form.getByRole('button', {
                name: paid
                    ? new RegExp(`^${labels.registration.payAction}`)
                    : labels.registration.freeAction,
            }),
        )
        await page.keyboard.press('Enter')
        await expect(page).toHaveURL(
            paid
                ? /\/event-registrations\/[^/]+\/checkout$/
                : /\/cabinet\/event-registrations\/[^/]+$/,
            { timeout: 60_000 },
        )

        if (!paid) {
            await expect(
                page.getByText(labels.status.states.placeConfirmed, { exact: true }).first(),
            ).toBeVisible()
            return
        }

        const groupId = new URL(page.url()).pathname.split('/').at(-2)!
        const checkout = `/event-registrations/${groupId}/checkout`
        const cabinet = `/cabinet/event-registrations/${groupId}`
        const localePosts: string[] = []
        page.on('request', (request) => {
            if (request.method() === 'POST') {
                localePosts.push(new URL(request.url()).pathname)
            }
        })
        await page.getByRole('button', { name: 'RU, Русский' }).click()
        await expect(page).toHaveURL(`/ru${checkout}`)
        await page.getByRole('button', { name: 'EN, English' }).click()
        await expect(page).toHaveURL(`/en${checkout}`)
        expect(localePosts).toEqual([`/en${checkout}`, `/ru${checkout}`])
        await page.goto(`/en${cabinet}`)
        await page.getByRole('link', { name: new RegExp(`^${labels.checkout.pay}`) }).click()
        await expect(page).toHaveURL(`/en${checkout}`)
        const session = await page.request.get('/api/participant/session')
        const { user } = (await session.json()) as { user: { id: string } }
        const headers = { 'x-participant-owner-id': user.id }

        async function snapshot() {
            const response = await page.request.get(
                `/api/participant/registration-groups/${groupId}/checkout?locale=en`,
                { headers },
            )
            expect(response.status()).toBe(200)
            return checkoutSnapshotSchema.parse(await response.json())
        }

        const initial = await snapshot()
        expect(initial.seats).toHaveLength(2)
        const removed = initial.seats.find(
            (seat) => seat.participant.name === 'Cancelled Colleague',
        )

        if (removed === undefined || initial.holdExpiresAt === null) {
            throw new Error('В исходной группе ожидаются бронь и отменяемое место')
        }

        const cancelled = await page.request.post(
            `/api/participant/registrations/${removed.registrationId}/cancellation`,
            {
                headers: {
                    ...headers,
                    origin: new URL(page.url()).origin,
                    'idempotency-key': randomUUID(),
                },
            },
        )
        expect(cancelled.status()).toBe(200)
        await page.reload()
        const current = await snapshot()
        expect(current.holdExpiresAt).toBe(initial.holdExpiresAt)
        expect(current.holdExpiresAt).toBeTruthy()
        expect(BigInt(current.amountMinor)).toBe(
            BigInt(initial.amountMinor) - BigInt(removed.amountMinor),
        )
        const participants = page.getByRole('list', { name: labels.checkout.participants })
        await expect(participants.getByRole('listitem')).toHaveCount(1)
        await expect(participants).toContainText(name)
        await expect(
            page.getByRole('region', { name: labels.checkout.deadline }).locator('time'),
        ).toHaveAttribute('datetime', initial.holdExpiresAt)
        const pay = page.getByRole('button', {
            name: `${labels.cabinet.list.pay} · ${eventPrice(current, locale)}`,
        })
        await pay.click()
        await page.getByRole('button', { name: 'Оплатить', exact: true }).click()
        await expect(page).toHaveURL(new RegExp(cabinet))
        await expect(
            page.getByText(labels.status.states.placeConfirmed, { exact: true }).first(),
        ).toBeVisible({ timeout: 60_000 })
        await page.reload()
        await expect(page).toHaveURL(new RegExp(cabinet))
        await expect(
            page.getByText(labels.status.states.placeConfirmed, { exact: true }).first(),
        ).toBeVisible()
        const detail = await page.request.get(
            `/api/participant/event-registrations/${groupId}?locale=en`,
            { headers },
        )
        const { group } = zMyRegistrationGroupResponse.parse(await detail.json())
        expect(group.groupId).toBe(groupId)
        expect(group.seats.map((seat) => seat.status).sort()).toEqual(['cancelled', 'confirmed'])
        const payments = group.seats.flatMap((seat) => seat.payment ?? [])
        expect(payments[0]).toMatchObject({ status: 'succeeded', amountMinor: current.amountMinor })
        expect(new Set(payments.map((payment) => payment.paymentId)).size).toBe(1)
    })
}

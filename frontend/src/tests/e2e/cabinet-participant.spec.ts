import { randomUUID } from 'node:crypto'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

import { fillGroup, groupReader, login } from '../registration-real/cabinet'

const labels = getMessages('en')

test('a colleague opens their own seat and cancels it after registration by a representative', async ({
    baseURL,
    browser,
    page,
}) => {
    test.setTimeout(150_000)
    const eventId = process.env.REAL_FREE_EVENT_ID

    if (eventId === undefined) {
        throw new Error('Для приёмки нужны бесплатное событие и Mailpit')
    }

    const colleague = `colleague-${randomUUID()}@example.test`
    const author = `author-${randomUUID()}@example.test`
    await login(page, `/en/events/${eventId}/registration`, author)
    await fillGroup(page, author, colleague)
    const form = page.getByRole('form', { name: labels.registration.title })
    await form.getByRole('button', { name: labels.registration.freeAction }).click()
    await expect(page).toHaveURL(/\/cabinet\/event-registrations\/[^/]+$/)
    const path = new URL(page.url()).pathname
    const groupId = path.split('/').at(-1)!
    const group = await groupReader(page, groupId)
    const original = await group()
    expect(original.seats).toHaveLength(2)
    const context = await browser.newContext({ baseURL })

    try {
        const participant = await context.newPage()
        await login(participant, path, colleague)
        const main = participant.getByRole('main')
        await expect(main).toContainText(colleague)
        await expect(main).not.toContainText(author)
        await participant.goto('/en/cabinet')
        const card = main.locator(`a[href*="${groupId}"]`).first()
        await expect(card).toBeVisible()
        await card.click()
        await expect(participant).toHaveURL(path)
        await expect(main).toContainText(colleague)
        await main.getByRole('button', { name: labels.cabinet.cancellationPreview.open }).click()
        const dialog = participant.getByRole('dialog')
        await dialog
            .getByRole('button', { name: labels.cabinet.cancellationPreview.confirm })
            .click()
        await expect
            .poll(async () => {
                const updated = await group()
                return Object.fromEntries(
                    updated.seats.map((seat) => [seat.registrationId, seat.status]),
                )
            })
            .toEqual(
                Object.fromEntries(
                    original.seats.map((seat) => [
                        seat.registrationId,
                        seat.participant.email === colleague ? 'cancelled' : 'confirmed',
                    ]),
                ),
            )
        await participant.goto('/en/cabinet')
        await expect(main.getByText(labels.cabinet.emptyCurrentTitle)).toBeVisible()
        await participant.goto(path)
        await expect(main).toContainText(labels.status.states.bookingCancelled)
    } finally {
        await context.close()
    }
})

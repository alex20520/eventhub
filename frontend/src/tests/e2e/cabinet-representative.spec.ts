import { randomUUID } from 'node:crypto'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

import { fillGroup, groupReader, login } from '../registration-real/cabinet'

test('the representative receives the colleague’s share back on the original group payment', async ({
    page,
}) => {
    test.setTimeout(180_000)
    const eventId = process.env.REAL_PAID_EVENT_ID

    if (eventId === undefined) {
        throw new Error('Для приёмки нужно платное событие с двумя местами')
    }

    const labels = getMessages('en')
    const author = `payer-${randomUUID()}@example.test`
    const colleague = `member-${randomUUID()}@example.test`
    await login(page, `/en/events/${eventId}/registration`, author)
    await fillGroup(page, author, colleague)
    await page
        .getByRole('form')
        .getByRole('button', { name: new RegExp(labels.registration.payAction) })
        .click()
    await expect(page).toHaveURL(/\/checkout$/)
    const groupId = new URL(page.url()).pathname.split('/').at(-2)!
    const group = await groupReader(page, groupId)
    await page.getByRole('button', { name: new RegExp(labels.cabinet.list.pay) }).click()
    await page.getByRole('button', { name: 'Оплатить', exact: true }).click()
    await expect(page).toHaveURL(new RegExp(`/cabinet/event-registrations/${groupId}`))
    await expect
        .poll(
            async () => {
                const current = await group()
                return current.seats.map((seat) => seat.status)
            },
            { timeout: 60_000 },
        )
        .toEqual(['confirmed', 'confirmed'])
    const paid = await group()
    const member = paid.seats.find((seat) => seat.participant.email === colleague)!
    const payer = paid.seats.find((seat) => seat.participant.email === author)!
    const payment = payer.payment!.find((item) => item.status === 'succeeded')!
    expect(member.payment).toContainEqual(expect.objectContaining({ paymentId: payment.paymentId }))
    await page.reload()
    await page
        .getByRole('row')
        .filter({ hasText: colleague })
        .getByRole('button', { name: labels.cabinet.cancellationPreview.open })
        .click()
    await page
        .getByRole('dialog')
        .getByRole('button', { name: labels.cabinet.cancellationPreview.confirm })
        .click()
    await expect
        .poll(
            async () => {
                const current = await group()
                return current.seats.find((seat) => seat.registrationId === member.registrationId)
                    ?.financial?.status
            },
            { timeout: 90_000, intervals: [1000, 3000] },
        )
        .toBe('refunded')
    const final = await group()
    expect(final.amountMinor).toBe(payer.amountMinor)
    expect(final.seats).toHaveLength(2)
    expect(final.seats).toContainEqual(
        expect.objectContaining({
            registrationId: payer.registrationId,
            status: 'confirmed',
            refund: null,
        }),
    )
    expect(final.seats).toContainEqual(
        expect.objectContaining({
            registrationId: member.registrationId,
            status: 'cancelled',
            refund: [
                expect.objectContaining({
                    paymentId: payment.paymentId,
                    amountMinor: member.amountMinor,
                    currency: member.currency,
                    reason: 'cancelled_share',
                    status: 'succeeded',
                }),
            ],
        }),
    )
})

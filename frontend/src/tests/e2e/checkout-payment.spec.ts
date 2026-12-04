import type { BrowserContext, Page, Request } from '@playwright/test'
import type { GroupPaymentResponse, GroupPaymentStatusResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { expect, test } from '@playwright/test'
import { zMyRegistrationGroupResponse } from '@repo/api/schemas'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { paymentOperationContextKey } from '#/modules/participant-session/operation-context'
import { assembleCheckoutSnapshot } from '#/modules/registration/checkout-snapshot'

// GET/POST оплаты заданы UI-фикстурами, настоящую границу сессии выполняет Next.js.
const baseURL = process.env.CHECKOUT_BASE_URL ?? 'http://localhost:3101'
test.use({ baseURL })
test.setTimeout(90_000)

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const groupId = '019b1000-0000-7000-8000-000000000004'
const paymentId = '019b1000-0000-7000-8000-000000000008'
const path = `/api/participant/registration-groups/${groupId}`
const deadline = '2099-12-03T10:15:00Z'
const gatewayUrl = 'https://gateway.example.test/checkout/server-group-attempt'

function attempt(
    status: GroupPaymentResponse['status'] = 'pending',
    version = 3,
): GroupPaymentResponse {
    return {
        groupId,
        paymentId,
        paymentVersion: version,
        currentPaymentVersion: version,
        attemptNumber: 1,
        status,
        amountMinor: 20_000,
        currency: 'RUB',
        holdExpiresAt: deadline,
        redirectUrl: status === 'pending' ? gatewayUrl : null,
        createdAt: '2026-12-03T10:00:00Z',
    }
}

async function prepare(
    page: Page,
    context: BrowserContext,
    locale: Locale = 'en',
    token = 'cabinet-owner',
) {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: token,
            url: baseURL,
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
    const response = await page.request.get(`${path}?locale=${locale}`, {
        headers: { 'x-participant-owner-id': ownerUserId },
    })
    expect(response.status()).toBe(200)
    const group = zMyRegistrationGroupResponse.parse(await response.json())
    group.group.holdExpiresAt = deadline
    group.group.amountMinor = 20_000
    group.group.currency = 'RUB'

    for (const seat of group.group.seats) {
        seat.status = 'pending_payment'
        seat.amountMinor = 10_000
        seat.currency = 'RUB'
        seat.holdExpiresAt = deadline
        seat.actions.pay = {
            allowed: true,
            reason: null,
            groupId,
            paymentVersion: 3,
            amountMinor: 20_000,
            currency: 'RUB',
            holdExpiresAt: deadline,
            paymentStatusUrl: `${path}/payment-status`,
        }
    }

    const current: GroupPaymentStatusResponse = {
        groupId,
        eventId: group.group.eventId,
        paymentVersion: 3,
        amountMinor: 20_000,
        currency: 'RUB',
        holdExpiresAt: deadline,
        seats: group.group.seats.map((seat) => ({
            registrationId: seat.registrationId,
            status: 'pending_payment',
            effectiveStatus: 'pending_payment',
            amountMinor: 10_000,
            currency: 'RUB',
        })),
        payment: null,
        offer: null,
    }
    const commands: Request[] = []
    let reads = 0
    let reply: (
        request: Request,
    ) => Promise<{ json: unknown; status: number } | null> = async () => ({
        status: 201,
        json: attempt(),
    })

    await page.route('**/api/participant/registration-groups/**', async (route) => {
        const request = route.request()
        const requestPath = new URL(request.url()).pathname

        if (requestPath === path && request.method() === 'GET') {
            await route.fulfill({ json: group })
        } else if (requestPath === `${path}/checkout`) {
            reads += 1
            await route.fulfill({ json: assembleCheckoutSnapshot(groupId, group.group, current) })
        } else if (requestPath === `${path}/payments` && request.method() === 'POST') {
            commands.push(request)
            const result = await reply(request)
            await (result === null ? route.abort('failed') : route.fulfill(result))
        } else {
            await route.fulfill({ status: 404, json: {} })
        }
    })
    await page.route('https://gateway.example.test/**', async (route) =>
        route.fulfill({ contentType: 'text/html', body: '<h1>Server gateway</h1>' }),
    )

    function setAttempt(value: GroupPaymentResponse) {
        current.payment = {
            ...value,
            capturedAt: null,
            accountedAt: null,
            signedSuccessReceivedAt: null,
            reviewStatus: 'not_required',
            refundedAmountMinor: 0,
            pendingRefundAmountMinor: 0,
        }
        current.offer =
            value.redirectUrl === null
                ? null
                : { paymentId: value.paymentId, redirectUrl: value.redirectUrl }
    }
    return {
        current,
        group,
        commands,
        setAttempt,
        reads: () => reads,
        reply: (value: typeof reply) => {
            reply = value
        },
        open: async () => {
            await page.goto(`/${locale}/event-registrations/${groupId}/checkout`)
            await page.getByRole('button', { name: getMessages(locale).checkout.retry }).click()
            await expect(
                page.getByRole('button', {
                    name: new RegExp(`^${getMessages(locale).cabinet.list.pay} ·`),
                }),
            ).toBeVisible({ timeout: 30_000 })
            await page.clock.setFixedTime(new Date('2099-12-03T10:00:00Z'))
        },
    }
}

// oxlint-disable-next-line vitest/prefer-each -- Playwright не предоставляет test.each.
for (const locale of ['ru', 'en'] as const) {
    test(`переходит из кабинета в исходный checkout и перечитывает предложение без POST: ${locale}`, async ({
        context,
        page,
    }) => {
        const data = await prepare(page, context, locale, 'cabinet-group-checkout')
        const labels = getMessages(locale)
        const commands: string[] = []
        page.on('request', (request) => {
            if (request.method() === 'POST') {
                commands.push(new URL(request.url()).pathname)
            }
        })
        await page.goto(`/${locale}/cabinet/event-registrations/${groupId}`)
        const link = page.getByRole('link', {
            name: `${labels.checkout.pay} · ${eventPrice(data.group.group, locale)}`,
            exact: true,
        })
        await expect(link).toBeVisible({ timeout: 30_000 })
        await expect(link).toHaveAttribute(
            'href',
            `/${locale}/event-registrations/${groupId}/checkout`,
        )
        expect(data.reads()).toBe(0)

        data.current.paymentVersion = 4
        data.current.amountMinor = 10_000
        data.current.seats[0]!.status = 'cancelled'
        data.current.seats[0]!.effectiveStatus = 'cancelled'
        data.group.group.amountMinor = 10_000
        data.group.group.seats[0]!.status = 'cancelled'
        data.group.group.seats[0]!.actions.pay = null
        const remainingPay = data.group.group.seats[1]!.actions.pay!
        remainingPay.paymentVersion = 4
        remainingPay.amountMinor = 10_000
        await link.click()
        await page.getByRole('button', { name: labels.checkout.retry }).click()
        await expect(page).toHaveURL(`/${locale}/event-registrations/${groupId}/checkout`)
        await expect(
            page.getByRole('button', { name: new RegExp(`^${labels.cabinet.list.pay} ·`) }),
        ).toBeVisible()
        expect(data.reads()).toBe(1)
        await expect(
            page
                .getByRole('region', { name: getMessages(locale).checkout.deadline })
                .locator('time'),
        ).toHaveAttribute('datetime', deadline)
        const participants = page.getByRole('list', { name: labels.checkout.participants })
        await expect(participants.getByRole('listitem')).toHaveCount(1)
        await expect(participants).toContainText(data.group.group.seats[1]!.participant.name)
        const total = page
            .getByText(labels.registration.total, { exact: true })
            .locator('..')
            .locator('strong')
        await expect(total).toBeVisible()
        await expect(total).toHaveText(eventPrice(data.current, locale))
        expect(commands).toEqual([])
        expect(data.commands).toEqual([])
    })

    test(`posts one group payment with the freshly read version and follows the server link: ${locale}`, async ({
        context,
        page,
    }) => {
        const data = await prepare(page, context, locale)
        await data.open()
        data.current.paymentVersion = 4

        for (const seat of data.group.group.seats) {
            if (seat.actions.pay) {
                seat.actions.pay.paymentVersion = 4
            }
        }

        data.reply(async () => {
            const result = attempt('pending', 4)
            data.setAttempt(result)
            return { status: 201, json: result }
        })
        const labels = getMessages(locale).checkout
        await page
            .getByRole('button', { name: new RegExp(`^${getMessages(locale).cabinet.list.pay} ·`) })
            .click()
        await expect(page).toHaveURL(gatewayUrl)
        expect(data.commands).toHaveLength(1)
        expect(data.commands[0]?.postDataJSON()).toEqual({ paymentVersion: 4 })
        expect(data.commands[0]?.headers()['idempotency-key']).toMatch(/^[a-f0-9-]{36}$/)
        expect(data.commands[0]?.headers()['x-participant-owner-id']).toBe(ownerUserId)
        expect(data.commands[0]?.headers().authorization).toBeUndefined()
        expect(data.reads()).toBe(3)
        await page.goto(`${baseURL}/${locale}/event-registrations/${groupId}/checkout`)
        await page.getByRole('button', { name: labels.retry }).click()
        await expect(
            page.getByRole('button', { name: new RegExp(labels.continuePayment) }),
        ).toBeVisible()
        expect(
            await page.evaluate((key) => sessionStorage.getItem(key), paymentOperationContextKey),
        ).toBeNull()
        expect(data.commands).toHaveLength(1)
    })
}

test('recovers a lost POST across reload with the same key and version without automatic submission', async ({
    context,
    page,
}) => {
    const data = await prepare(page, context)
    const labels = getMessages('en').checkout
    data.reply(async () => {
        data.setAttempt(attempt())
        return null
    })
    await data.open()
    await page.getByRole('button', { name: /^Pay ·/ }).click()
    await expect(page.getByText(labels.paymentUnknown, { exact: true })).toBeVisible()
    const original = data.commands[0]!
    expect(
        await page.evaluate(
            (key) => JSON.parse(sessionStorage.getItem(key)!),
            paymentOperationContextKey,
        ),
    ).toMatchObject({
        ownerUserId,
        operations: [{ groupId, paymentVersion: 3, key: original.headers()['idempotency-key'] }],
    })
    await page.reload()
    await page.getByRole('button', { name: labels.retry }).click()
    await expect(page.getByRole('button', { name: labels.recoverPayment })).toBeVisible()
    expect(data.commands).toHaveLength(1)
    data.reply(async () => ({ status: 200, json: attempt() }))
    await page.getByRole('button', { name: labels.recoverPayment }).click()
    await expect(page).toHaveURL(gatewayUrl)
    expect(data.commands).toHaveLength(2)
    expect(data.commands[1]?.headers()['idempotency-key']).toBe(
        original.headers()['idempotency-key'],
    )
    expect(data.commands[1]?.postDataJSON()).toEqual(original.postDataJSON())
})

test('starts a new operation only explicitly after a final rejection, retaining the original deadline', async ({
    context,
    page,
}) => {
    const data = await prepare(page, context)
    const labels = getMessages('en').checkout
    data.reply(async () => {
        data.setAttempt(attempt('failed'))
        return { status: 201, json: attempt('failed') }
    })
    await data.open()
    await page.getByRole('button', { name: /^Pay ·/ }).click()
    await expect(page.getByText(labels.paymentRejected, { exact: true })).toBeVisible()
    expect(data.commands).toHaveLength(1)
    await page.clock.setFixedTime(new Date('2099-12-03T10:01:00Z'))
    expect(data.commands).toHaveLength(1)
    expect(
        await page
            .getByRole('region', { name: labels.deadline })
            .locator('time')
            .getAttribute('datetime'),
    ).toBe(deadline)
    data.reply(async () => {
        const result = { ...attempt(), attemptNumber: 2 }
        data.setAttempt(result)
        return { status: 201, json: result }
    })
    await page.getByRole('button', { name: new RegExp(labels.retryPayment) }).click()
    await expect(page).toHaveURL(gatewayUrl)
    expect(data.commands).toHaveLength(2)
    expect(data.commands[1]?.headers()['idempotency-key']).not.toBe(
        data.commands[0]?.headers()['idempotency-key'],
    )
    expect(data.commands[1]?.postDataJSON()).toEqual({ paymentVersion: 3 })
})

test('retains the original operation for 202 uncertain and never creates another attempt automatically', async ({
    context,
    page,
}) => {
    const data = await prepare(page, context)
    const labels = getMessages('en').checkout
    data.reply(async () => {
        data.setAttempt(attempt('uncertain'))
        return { status: 202, json: attempt('uncertain') }
    })
    await data.open()
    await page.getByRole('button', { name: /^Pay ·/ }).click()
    await expect(page.getByRole('button', { name: labels.recoverPayment })).toBeVisible()
    await page.clock.setFixedTime(new Date('2099-12-03T10:00:03Z'))
    expect(data.commands).toHaveLength(1)
    expect(page.url()).not.toContain('gateway')
    data.reply(async () => {
        data.setAttempt(attempt())
        return { status: 200, json: attempt() }
    })
    await page.getByRole('button', { name: labels.recoverPayment }).click()
    await expect(page).toHaveURL(gatewayUrl)
    expect(data.commands[1]?.headers()['idempotency-key']).toBe(
        data.commands[0]?.headers()['idempotency-key'],
    )
})

test('does not navigate on a delayed payment response after the original deadline', async ({
    context,
    page,
}) => {
    const data = await prepare(page, context)
    const labels = getMessages('en').checkout
    let release: () => void = () => undefined
    const gate = new Promise<void>((resolve) => {
        release = resolve
    })
    data.reply(async () => {
        await gate
        data.setAttempt(attempt())
        return { status: 201, json: attempt() }
    })
    await data.open()
    await page.getByRole('button', { name: /^Pay ·/ }).click()
    await expect.poll(() => data.commands.length).toBe(1)
    await page.clock.setFixedTime(new Date(deadline))
    release()
    await expect(page.getByText(labels.deadlineReached, { exact: true })).toBeVisible()
    await expect(
        page.getByText(getMessages('en').registration.reservationExpired, { exact: false }),
    ).toHaveCount(0)
    expect(page.url()).toContain(`/event-registrations/${groupId}/checkout`)
    await expect(
        page.getByRole('button', { name: new RegExp(labels.continuePayment) }),
    ).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Pay ·/ })).toHaveCount(0)
    expect(data.commands).toHaveLength(1)
})

test('does not submit at the deadline after the pre-payment read', async ({ context, page }) => {
    const data = await prepare(page, context)
    const labels = getMessages('en').checkout
    await data.open()
    // Устаревший экран ещё показывает кнопку, но свежее чтение уже вернуло истёкший срок.
    data.current.holdExpiresAt = '2099-12-03T10:00:00Z'
    await page.getByRole('button', { name: /^Pay ·/ }).click()
    await expect(page.getByText(labels.paymentUnavailable, { exact: true })).toBeVisible()
    expect(data.commands).toHaveLength(0)
})

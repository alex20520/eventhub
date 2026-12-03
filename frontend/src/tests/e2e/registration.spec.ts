import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

// These tests use explicit same-origin route fixtures. They cover browser state and
// request construction; generated SDK/server transport coverage lives in unit tests.
test.use({ viewport: { width: 1280, height: 900 } })
test.setTimeout(60_000)

const owner = { user: { id: 'participant-one' } }
const groupId = '00000000-0000-4000-8000-000000000042'
const registrationId = '00000000-0000-4000-8000-000000000043'

function registrationResponse({
    amountMinor,
    status,
}: {
    amountMinor: number
    status: 'confirmed' | 'pending_payment'
}) {
    return {
        groupId,
        eventId: 'catalog-one',
        amountMinor,
        holdExpiresAt: amountMinor === 0 ? null : '2099-12-10T12:00:00Z',
        currency: amountMinor === 0 ? null : 'RUB',
        seats: [
            {
                registrationId,
                participantName: 'First Colleague',
                status,
                amountMinor,
                currency: amountMinor === 0 ? null : 'RUB',
            },
        ],
    }
}

async function mockParticipantApi(
    page: Page,
    {
        amountMinor = 0,
        delayed = false,
        status = 201,
    }: { amountMinor?: number; delayed?: boolean; status?: 200 | 201 } = {},
) {
    const registrations: { body: unknown; key: string | undefined }[] = []

    await page.route('**/api/participant/**', async (route) => {
        const request = route.request()

        if (
            new URL(request.url()).pathname ===
            `/api/participant/registration-groups/${groupId}/payment-status`
        ) {
            await route.fulfill({
                status: 200,
                json: {
                    ...registrationResponse({
                        amountMinor,
                        status: amountMinor === 0 ? 'confirmed' : 'pending_payment',
                    }),
                    paymentVersion: 1,
                    seats: [
                        {
                            registrationId,
                            status: 'pending_payment',
                            effectiveStatus: 'pending_payment',
                            amountMinor,
                            currency: 'RUB',
                        },
                    ],
                    payment: null,
                    offer: null,
                },
            })
            return
        }

        if (request.url().endsWith('/api/participant/session') && request.method() === 'GET') {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(owner),
            })
            return
        }

        if (
            request.url().endsWith('/api/participant/registrations') &&
            request.method() === 'POST'
        ) {
            expect(request.headers()['x-participant-owner-id']).toBe(owner.user.id)
            registrations.push({
                body: request.postDataJSON(),
                key: request.headers()['idempotency-key'],
            })

            if (delayed) {
                await new Promise<void>((resolve) => {
                    setTimeout(resolve, 250)
                })
            }

            await route.fulfill({
                status,
                contentType: 'application/json',
                body: JSON.stringify(
                    registrationResponse({
                        amountMinor,
                        status: amountMinor === 0 ? 'confirmed' : 'pending_payment',
                    }),
                ),
            })
            return
        }

        await route.fulfill({ status: 404, contentType: 'application/json', body: '{}' })
    })

    return registrations
}

test('creates a free individual registration and renders server IDs immediately', async ({
    page,
}) => {
    const labels = getMessages('en')
    const registrations = await mockParticipantApi(page)
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.registration.title })
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .fill('First Colleague')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .fill('first@example.com')
    await form.getByRole('button', { name: labels.registration.submit }).click()

    await expect(page.getByText(groupId)).toBeVisible()
    expect(registrations).toHaveLength(1)
    expect(registrations[0]).toMatchObject({
        body: {
            eventId: 'catalog-one',
            participants: [{ name: 'First Colleague', email: 'first@example.com' }],
        },
    })
    expect(registrations[0]?.key).toBeTruthy()
})

test('creates a paid group for colleagues without requiring their accounts', async ({ page }) => {
    const labels = getMessages('en')
    const registrations = await mockParticipantApi(page, { amountMinor: 1000 })
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.registration.title })
    await form.getByRole('radio', { name: labels.registration.group, exact: true }).check()
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .fill('First Colleague')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .fill('first@example.com')
    await form.getByRole('button', { name: labels.registration.add }).click()
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .nth(1)
        .fill('Second Colleague')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .nth(1)
        .fill('second@example.com')
    await form.getByRole('button', { name: labels.registration.submit }).click()

    await expect(page.getByText(groupId)).toBeVisible()
    expect(registrations[0]?.body).toEqual({
        eventId: 'catalog-one',
        participants: [
            { name: 'First Colleague', email: 'first@example.com' },
            { name: 'Second Colleague', email: 'second@example.com' },
        ],
    })
})

test('reads the current state after a 200 replay', async ({ page }) => {
    const labels = getMessages('en')
    const registrations = await mockParticipantApi(page, { status: 200, amountMinor: 1000 })
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.registration.title })
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .fill('First Colleague')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .fill('first@example.com')
    await form.getByRole('button', { name: labels.registration.submit }).click()

    await expect(
        page.getByText(labels.registration.currentStateTitle, { exact: true }),
    ).toBeVisible()
    await expect(page.getByText(labels.registration.pendingPayment, { exact: true })).toBeVisible()
    expect(registrations).toHaveLength(1)
})

test('does not create an independent operation on double submit', async ({ page }) => {
    const labels = getMessages('en')
    const registrations = await mockParticipantApi(page, { delayed: true })
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.registration.title })
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .fill('First Colleague')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .fill('first@example.com')
    const submit = form.getByRole('button', { name: labels.registration.submit })
    await submit.click()
    await expect(submit).toBeDisabled()
    expect(registrations).toHaveLength(1)
    await expect(page.getByText(groupId)).toBeVisible()
})

test('warns before the request when operation storage is unavailable', async ({ page }) => {
    const labels = getMessages('en')
    const registrations = await mockParticipantApi(page)
    await page.addInitScript(() => {
        const original = Storage.prototype.setItem.bind(Storage.prototype)

        Storage.prototype.setItem = function setItem(key, value) {
            if (key === 'eventhub-participant-operation') {
                throw new Error('storage disabled')
            }

            original(key, value)
        }
    })
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.registration.title })
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .fill('First Colleague')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .fill('first@example.com')
    await form.getByRole('button', { name: labels.registration.submit }).click()
    await expect(
        page.getByText(labels.registration.storageUnavailable, { exact: true }),
    ).toBeVisible()
    expect(registrations).toHaveLength(0)
    await form.getByRole('button', { name: labels.registration.continueWithoutRecovery }).click()
    await expect(page.getByText(groupId)).toBeVisible()
    expect(registrations).toHaveLength(1)
})

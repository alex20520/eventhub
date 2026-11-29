import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

// Fixture-based route tests: these verify browser state and request identity,
// not Symfony/backend enforcement or independent visitor limits.
test.use({ viewport: { width: 1280, height: 900 } })
test.setTimeout(60_000)

const accepted = {
    groupId: 'group-fixture-errors',
    eventId: 'catalog-one',
    amountMinor: 0,
    holdExpiresAt: null,
    currency: null,
    seats: [
        {
            registrationId: 'seat-fixture-errors',
            participantName: 'First Colleague',
            status: 'confirmed',
            amountMinor: 0,
            currency: null,
        },
    ],
}

async function routeSessionAndRegistration(
    page: Page,
    responses: { body: unknown; headers?: Record<string, string>; status: number }[],
) {
    const registrations: { body: unknown; key: string | undefined }[] = []

    await page.route('**/api/participant/**', async (route) => {
        const request = route.request()

        if (request.url().endsWith('/api/participant/session') && request.method() === 'GET') {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ user: { id: 'participant-one' } }),
            })
            return
        }

        if (
            request.url().endsWith('/api/participant/registrations') &&
            request.method() === 'POST'
        ) {
            expect(request.headers()['x-participant-owner-id']).toBe('participant-one')
            const response = responses[registrations.length]
            registrations.push({
                body: request.postDataJSON(),
                key: request.headers()['idempotency-key'],
            })

            if (response === undefined) {
                await route.fulfill({ status: 500, body: '' })
                return
            }

            await route.fulfill({
                status: response.status,
                contentType: 'application/json',
                headers: response.headers,
                body: JSON.stringify(response.body),
            })
            return
        }

        await route.fulfill({ status: 404, contentType: 'application/json', body: '{}' })
    })

    return registrations
}

test('fixture refusal keeps values and requires an explicit corrected operation', async ({
    page,
}) => {
    const labels = getMessages('en').registration
    const registrations = await routeSessionAndRegistration(page, [
        {
            status: 409,
            body: {
                error: {
                    code: 'already_registered',
                    details: { emails: ['occupied@example.org'] },
                    requestId: 'EH-REQ-0123456789abcdef01234567',
                },
            },
        },
        { status: 201, body: accepted },
    ])
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.title })
    const name = form.getByRole('textbox', { name: labels.name, exact: true })
    const email = form.getByRole('textbox', { name: labels.email, exact: true })
    await name.fill('First Colleague')
    await email.fill('occupied@example.org')
    await form.getByRole('button', { name: labels.submit }).click()

    await expect(email).toHaveValue('occupied@example.org')
    await expect(email).toHaveAccessibleDescription(labels.alreadyRegisteredField)
    await expect(form.getByText('EH-REQ-0123456789abcdef01234567', { exact: true })).toBeVisible()
    expect(registrations).toHaveLength(1)

    await email.fill('corrected@example.org')
    await form.getByRole('button', { name: labels.submit }).click()
    await expect(page.getByText('group-fixture-errors', { exact: true })).toBeVisible()
    expect(registrations).toHaveLength(2)
    expect(registrations[0]?.body).not.toEqual(registrations[1]?.body)
    expect(registrations[0]?.key).toBeTruthy()
    expect(registrations[1]?.key).toBeTruthy()
    expect(registrations[0]?.key).not.toBe(registrations[1]?.key)
})

test('fixture 429 uses the header delay and allows only a manual retry with the same operation', async ({
    page,
}) => {
    const labels = getMessages('en').registration
    const registrations = await routeSessionAndRegistration(page, [
        {
            status: 429,
            headers: { 'Retry-After': '1' },
            body: { error: { code: 'rate_limited', details: { retry_after: 9 } } },
        },
        { status: 201, body: accepted },
    ])
    await page.goto('/en/events/catalog-one/registration')
    const form = page.getByRole('form', { name: labels.title })
    await form.getByRole('textbox', { name: labels.name, exact: true }).fill('First Colleague')
    await form.getByRole('textbox', { name: labels.email, exact: true }).fill('first@example.org')
    await form.getByRole('button', { name: labels.submit }).click()

    await expect(
        form.getByText(labels.retryAfter.replace('{seconds}', '1'), { exact: true }),
    ).toBeVisible()
    await expect(form.getByRole('button', { name: labels.retrySubmission })).toBeDisabled()
    expect(registrations).toHaveLength(1)
    await page.waitForTimeout(1200)
    await expect(form.getByRole('button', { name: labels.retrySubmission })).toBeEnabled()
    await form.getByRole('button', { name: labels.retrySubmission }).click()
    await expect(page.getByText('group-fixture-errors', { exact: true })).toBeVisible()
    expect(registrations).toHaveLength(2)
    expect(registrations[0]?.body).toEqual(registrations[1]?.body)
    expect(registrations[0]?.key).toBe(registrations[1]?.key)
})

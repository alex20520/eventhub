import type { Page } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import { participantOperationContextKey } from '#/modules/participant-session/operation-context'

// All registration routes in this file are explicit fixture-backed simulations.
// They prove client recovery behavior only; no Symfony group/payment API is used.
test.use({ viewport: { width: 1280, height: 900 } })
test.setTimeout(60_000)

const accepted = {
    groupId: 'group-recovered-42',
    eventId: 'catalog-one',
    amountMinor: 0,
    holdExpiresAt: null,
    currency: null,
    seats: [
        {
            registrationId: 'seat-recovered-42',
            participantName: 'Original Colleague',
            status: 'confirmed',
            amountMinor: 0,
            currency: null,
        },
    ],
}

async function routeRecoveryApi(
    page: Page,
    {
        registration,
        sessionOwner = 'participant-one',
    }: {
        registration:
            | 'abort-once'
            | 'accepted'
            | 'conflict'
            | 'definitive-refusal'
            | 'rate-limit-then-accepted'
        sessionOwner?: string
    },
) {
    const requests: { body: unknown; key: string | undefined }[] = []
    const acceptedByOperation = new Map<string, { body: unknown; response: typeof accepted }>()
    let effectCount = 0
    let registrationCount = 0

    // oxlint-disable-next-line sonarjs/cognitive-complexity -- fixture state models the backend contract.
    await page.route('**/api/participant/**', async (route) => {
        const request = route.request()

        if (request.url().endsWith('/api/participant/session') && request.method() === 'GET') {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ user: { id: sessionOwner } }),
            })
            return
        }

        if (
            request.url().endsWith('/api/participant/registrations') &&
            request.method() === 'POST'
        ) {
            expect(request.headers()['x-participant-owner-id']).toBe(sessionOwner)
            requests.push({
                body: request.postDataJSON() as unknown,
                key: request.headers()['idempotency-key'],
            })
            registrationCount += 1

            if (registration === 'conflict' && registrationCount === 1) {
                await route.fulfill({
                    status: 409,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        error: { code: 'idempotency_key_conflict', details: {} },
                    }),
                })
                return
            }

            if (registration === 'definitive-refusal' && registrationCount === 1) {
                await route.fulfill({
                    status: 409,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        error: {
                            code: 'already_registered',
                            details: { emails: ['original@example.com'] },
                        },
                    }),
                })
                return
            }

            if (registration === 'rate-limit-then-accepted' && registrationCount === 1) {
                await route.fulfill({
                    status: 429,
                    headers: { 'Retry-After': '10' },
                    contentType: 'application/json',
                    body: JSON.stringify({
                        error: { code: 'rate_limited', details: { retry_after: 9 } },
                    }),
                })
                return
            }

            const key = request.headers()['idempotency-key'] ?? ''
            const body = request.postDataJSON() as unknown
            const operationId = `${sessionOwner}:${key}`
            const previous = acceptedByOperation.get(operationId)

            if (previous !== undefined) {
                if (JSON.stringify(previous.body) !== JSON.stringify(body)) {
                    await route.fulfill({
                        status: 409,
                        contentType: 'application/json',
                        body: JSON.stringify({
                            error: { code: 'idempotency_key_conflict', details: {} },
                        }),
                    })
                    return
                }

                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify(previous.response),
                })
                return
            }

            effectCount += 1
            const response = {
                ...accepted,
                groupId: accepted.groupId,
                eventId:
                    typeof body === 'object' && body !== null && 'eventId' in body
                        ? String(body.eventId)
                        : accepted.eventId,
            }
            acceptedByOperation.set(operationId, { body, response })

            if (registration === 'abort-once' && registrationCount === 1) {
                await route.abort('connectionreset')
                return
            }

            await route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify(response),
            })
            return
        }

        await route.fulfill({ status: 404, contentType: 'application/json', body: '{}' })
    })

    return { effectCount: () => effectCount, requests }
}

async function fillRegistration(page: Page) {
    const labels = getMessages('en').registration
    const form = page.getByRole('form', { name: labels.title })
    await form.getByRole('textbox', { name: labels.name, exact: true }).fill('Original Colleague')
    await form
        .getByRole('textbox', { name: labels.email, exact: true })
        .fill('original@example.com')
    return { form, labels }
}

test('recovers an accepted request after a lost response with one key and one group', async ({
    page,
}) => {
    const fixture = await routeRecoveryApi(page, { registration: 'abort-once' })
    const { requests } = fixture
    await page.goto('/en/events/catalog-one/registration')
    const { form, labels } = await fillRegistration(page)
    await form.getByRole('button', { name: labels.submit }).click()
    await expect(form.getByText(labels.submissionUnavailable, { exact: true })).toBeVisible()

    await page.reload()
    const recovered = page.getByRole('button', { name: labels.recoverOperation })
    await expect(recovered).toBeVisible()
    expect(requests).toHaveLength(1)
    await recovered.click()
    await page.getByRole('button', { name: labels.retrySubmission }).click()
    await expect(page.getByText(accepted.groupId, { exact: true })).toBeVisible()

    expect(requests).toHaveLength(2)
    expect(requests[0]?.body).toEqual(requests[1]?.body)
    expect(requests[0]?.key).toBe(requests[1]?.key)
    expect(fixture.effectCount()).toBe(1)
})

test('does not create again after an accepted context is reloaded', async ({ page }) => {
    const fixture = await routeRecoveryApi(page, { registration: 'accepted' })
    const { requests } = fixture
    await page.goto('/en/events/catalog-one/registration')
    const { form, labels } = await fillRegistration(page)
    await form.getByRole('button', { name: labels.submit }).click()
    await expect(page.getByText(accepted.groupId, { exact: true })).toBeVisible()
    expect(requests).toHaveLength(1)

    await page.reload()
    await expect(page.getByText(labels.recoveryAccepted, { exact: true })).toBeVisible()
    expect(requests).toHaveLength(1)
    await expect(page.getByText('Original Colleague', { exact: true })).not.toBeVisible()
    expect(fixture.effectCount()).toBe(1)
})

test('keeps idempotency conflicts explicit across reload without rotating the key', async ({
    page,
}) => {
    const fixture = await routeRecoveryApi(page, { registration: 'conflict' })
    const { requests } = fixture
    await page.goto('/en/events/catalog-one/registration')
    const { form, labels } = await fillRegistration(page)
    await form.getByRole('button', { name: labels.submit }).click()
    await expect(
        form.getByRole('alert').getByText(labels.idempotencyConflict, { exact: true }),
    ).toBeVisible()
    expect(requests).toHaveLength(1)

    await page.reload()
    await expect(page.getByRole('status', { name: labels.idempotencyConflict })).toBeVisible()
    expect(requests).toHaveLength(1)
})

test('recovers a definitive refusal into a corrected new operation', async ({ page }) => {
    await page.addInitScript(
        ({ key }) => {
            if (sessionStorage.getItem(key) !== null) {
                return
            }

            sessionStorage.setItem(
                key,
                JSON.stringify({
                    version: 1,
                    status: 'pending',
                    ownerUserId: 'participant-one',
                    eventId: 'catalog-one',
                    key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                    body: {
                        eventId: 'catalog-one',
                        participants: [
                            { name: 'Original Colleague', email: 'original@example.com' },
                        ],
                    },
                }),
            )
        },
        { key: participantOperationContextKey },
    )
    const fixture = await routeRecoveryApi(page, { registration: 'definitive-refusal' })
    const { requests } = fixture
    await page.goto('/en/events/catalog-one/registration')
    const labels = getMessages('en').registration
    await page.getByRole('button', { name: labels.recoverOperation }).click()
    await page.getByRole('button', { name: labels.retrySubmission }).click()
    await expect(page.getByText(labels.alreadyRegistered, { exact: true })).toBeVisible()
    await page
        .getByRole('textbox', { name: labels.email, exact: true })
        .fill('replacement@example.com')
    await page.getByRole('button', { name: labels.submit }).click()
    await expect(page.getByText(accepted.groupId, { exact: true })).toBeVisible()

    expect(requests).toHaveLength(2)
    expect(requests[0]?.key).not.toBe(requests[1]?.key)
    expect(requests[1]?.body).toEqual({
        eventId: 'catalog-one',
        participants: [{ name: 'Original Colleague', email: 'replacement@example.com' }],
    })
    expect(fixture.effectCount()).toBe(1)
})

test('keeps a recovered 429 delay visible after reload and retries once', async ({ page }) => {
    await page.addInitScript(
        ({ key }) => {
            if (sessionStorage.getItem(key) !== null) {
                return
            }

            sessionStorage.setItem(
                key,
                JSON.stringify({
                    version: 1,
                    status: 'pending',
                    ownerUserId: 'participant-one',
                    eventId: 'catalog-one',
                    key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                    body: {
                        eventId: 'catalog-one',
                        participants: [
                            { name: 'Original Colleague', email: 'original@example.com' },
                        ],
                    },
                }),
            )
        },
        { key: participantOperationContextKey },
    )
    const fixture = await routeRecoveryApi(page, { registration: 'rate-limit-then-accepted' })
    const { requests } = fixture
    await page.goto('/en/events/catalog-one/registration')
    const labels = getMessages('en').registration
    await page.getByRole('button', { name: labels.recoverOperation }).click()
    await page.getByRole('button', { name: labels.retrySubmission }).click()
    await expect(page.getByText(labels.retryAfter.replace('{seconds}', '10'))).toBeVisible()
    await expect(page.getByRole('button', { name: labels.retrySubmission })).toHaveCount(1)
    expect(
        await page.evaluate(
            (key) => JSON.parse(sessionStorage.getItem(key) ?? 'null'),
            participantOperationContextKey,
        ),
    ).toMatchObject({ status: 'pending', retryAfterUntil: expect.any(Number) })

    await page.reload()
    await expect(page.getByText(/Try again in \d+ seconds\./)).toBeVisible()
    await expect(page.getByRole('button', { name: labels.recoverOperation })).toBeVisible()
    expect(requests).toHaveLength(1)
    await page.getByRole('button', { name: labels.recoverOperation }).click()
    await expect(page.getByText(/Try again in \d+ seconds\./)).toBeVisible()
    await expect(page.getByRole('button', { name: labels.retrySubmission })).toHaveCount(1)
    await expect(page.getByRole('button', { name: labels.retrySubmission })).toBeDisabled()
    await page.waitForTimeout(10_100)
    await page.getByRole('button', { name: labels.retrySubmission }).click()
    await expect(page.getByText(accepted.groupId, { exact: true })).toBeVisible()
    expect(requests).toHaveLength(2)
    expect(requests[0]?.key).toBe(requests[1]?.key)
    expect(requests[0]?.body).toEqual(requests[1]?.body)
    expect(fixture.effectCount()).toBe(1)
})

test('same-owner reauthentication offers recovery without auto-posting', async ({ page }) => {
    let authenticated = true
    let registrationCount = 0
    const requests: { body: unknown; key: string | undefined }[] = []
    await page.route('**/api/participant/**', async (route) => {
        const request = route.request()
        const path = new URL(request.url()).pathname

        if (path === '/api/participant/session' && request.method() === 'GET') {
            await route.fulfill({
                status: authenticated ? 200 : 401,
                contentType: 'application/json',
                body: JSON.stringify(
                    authenticated
                        ? { user: { id: 'participant-one' } }
                        : { error: { code: 'unauthorized' } },
                ),
            })
            return
        }

        if (path === '/api/participant/email-codes') {
            await route.fulfill({ status: 202, body: '' })
            return
        }

        if (path === '/api/participant/sessions') {
            authenticated = true
            await route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify({ authenticated: true }),
            })
            return
        }

        if (path === '/api/participant/registrations') {
            expect(request.headers()['x-participant-owner-id']).toBe('participant-one')
            requests.push({
                body: request.postDataJSON(),
                key: request.headers()['idempotency-key'],
            })
            registrationCount += 1

            if (registrationCount === 1) {
                authenticated = false
                await route.abort('connectionreset')
                return
            }

            await route.fulfill({
                status: 201,
                contentType: 'application/json',
                body: JSON.stringify(accepted),
            })
            return
        }

        await route.fulfill({ status: 404, body: '{}' })
    })

    await page.goto('/en/events/catalog-one/registration')
    const { form, labels } = await fillRegistration(page)
    await form.getByRole('button', { name: labels.submit }).click()
    const authLabels = getMessages('en').auth
    // The postflight identity check now observes expiry before a reload.
    await expect(page.getByText(authLabels.sessionExpired)).toBeVisible()
    await page.reload()
    await expect(page.getByText(authLabels.sessionExpired)).toBeVisible()
    await page.getByRole('textbox', { name: authLabels.email }).fill('person@example.com')
    await page.getByRole('button', { name: authLabels.sendCode }).click()
    await page.getByRole('textbox', { name: authLabels.code }).fill('012345')
    await page.getByRole('button', { name: authLabels.verifyCode }).click()
    await expect(page).toHaveURL('/en/events/catalog-one/registration')
    await expect(page.getByRole('button', { name: labels.recoverOperation })).toBeVisible()
    expect(requests).toHaveLength(1)
    await page.getByRole('button', { name: labels.recoverOperation }).click()
    await expect(page.getByRole('button', { name: labels.retrySubmission })).toBeVisible()
    expect(requests).toHaveLength(1)
    await page.getByRole('button', { name: labels.retrySubmission }).click()
    await expect(page.getByText(accepted.groupId, { exact: true })).toBeVisible()
    expect(requests).toHaveLength(2)
})

test('different owner cannot see or submit another owner recovery data', async ({ page }) => {
    const fixture = await routeRecoveryApi(page, {
        registration: 'accepted',
        sessionOwner: 'participant-two',
    })
    const { requests } = fixture
    await page.addInitScript(
        ({ key }) => {
            sessionStorage.setItem(
                key,
                JSON.stringify({
                    version: 1,
                    status: 'pending',
                    ownerUserId: 'participant-one',
                    eventId: 'catalog-one',
                    key: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
                    body: {
                        eventId: 'catalog-one',
                        participants: [{ name: 'Old Owner Name', email: 'old-owner@example.com' }],
                    },
                }),
            )
        },
        { key: participantOperationContextKey },
    )
    await page.goto('/en/events/catalog-one/registration')
    await expect(
        page.getByRole('form', { name: getMessages('en').registration.title }),
    ).toBeVisible()
    await expect(page.locator('body')).not.toContainText('Old Owner Name')
    await expect(page.locator('body')).not.toContainText('old-owner@example.com')
    expect(
        await page.evaluate((key) => sessionStorage.getItem(key), participantOperationContextKey),
    ).toBeNull()
    expect(requests).toHaveLength(0)
})

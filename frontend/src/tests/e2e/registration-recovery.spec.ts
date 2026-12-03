import type { Page } from '@playwright/test'
import type { GroupPaymentStatusResponse, RegistrationResponse } from '@repo/api'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import { participantOperationContextKey } from '#/modules/participant-session/operation-context'

// All registration routes in this file are explicit fixture-backed simulations.
// They prove client recovery behavior only; no Symfony group/payment API is used.
test.use({ viewport: { width: 1280, height: 900 } })
test.setTimeout(60_000)

const accepted: RegistrationResponse = {
    groupId: '00000000-0000-4000-8000-000000000042',
    eventId: 'catalog-one',
    amountMinor: 0,
    holdExpiresAt: null,
    currency: null,
    seats: [
        {
            registrationId: '00000000-0000-4000-8000-000000000043',
            participantName: 'Original Colleague',
            status: 'confirmed',
            amountMinor: 0,
            currency: null,
        },
    ],
}

const paidAccepted: RegistrationResponse = {
    ...accepted,
    amountMinor: 1000,
    currency: 'RUB',
    holdExpiresAt: '2026-01-01T12:15:00Z',
    seats: accepted.seats.map((seat) => ({
        ...seat,
        status: 'pending_payment',
        amountMinor: 1000,
        currency: 'RUB',
    })),
}

function currentStatus(snapshot: RegistrationResponse): GroupPaymentStatusResponse {
    return {
        groupId: snapshot.groupId,
        eventId: snapshot.eventId,
        paymentVersion: 1,
        amountMinor: 0,
        currency: snapshot.currency ?? null,
        holdExpiresAt: snapshot.holdExpiresAt,
        seats: snapshot.seats.map((seat) => ({
            registrationId: seat.registrationId,
            status: seat.status,
            amountMinor: seat.amountMinor,
            currency: seat.currency ?? null,
            effectiveStatus: seat.status === 'pending_payment' ? 'expired' : seat.status,
        })),
        payment: null,
        offer: null,
    }
}

async function routeRecoveryApi(
    page: Page,
    {
        registration,
        sessionOwner = 'participant-one',
        snapshot = accepted,
    }: {
        registration:
            | 'abort-once'
            | 'accepted'
            | 'conflict'
            | 'definitive-refusal'
            | 'rate-limit-then-accepted'
        sessionOwner?: string
        snapshot?: RegistrationResponse
    },
) {
    const requests: { body: unknown; key: string | undefined }[] = []
    const statusRequests: string[] = []
    const acceptedByOperation = new Map<string, { body: unknown; response: typeof accepted }>()
    let effectCount = 0
    let registrationCount = 0

    // oxlint-disable-next-line sonarjs/cognitive-complexity -- fixture state models the backend contract.
    await page.route('**/api/participant/**', async (route) => {
        const request = route.request()

        if (
            new URL(request.url()).pathname ===
            `/api/participant/registration-groups/${snapshot.groupId}/payment-status`
        ) {
            expect(request.method()).toBe('GET')
            expect(request.headers()['x-participant-owner-id']).toBe(sessionOwner)
            statusRequests.push(snapshot.groupId)
            await route.fulfill({ status: 200, json: currentStatus(snapshot) })
            return
        }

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
                ...snapshot,
                groupId:
                    effectCount === 1 ? snapshot.groupId : '00000000-0000-4000-8000-000000000044',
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

    return { effectCount: () => effectCount, requests, statusRequests }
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
    await expect.poll(() => fixture.statusRequests).toEqual([accepted.groupId])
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
    await expect.poll(() => fixture.statusRequests).toEqual([accepted.groupId])
})

test('reads expired status after a 200 replay and starts a new registration only explicitly', async ({
    page,
}) => {
    const fixture = await routeRecoveryApi(page, {
        registration: 'abort-once',
        snapshot: paidAccepted,
    })
    await page.goto('/en/events/catalog-one/registration')
    const { form, labels } = await fillRegistration(page)
    await form.getByRole('button', { name: labels.submit }).click()
    await expect(form.getByText(labels.submissionUnavailable, { exact: true })).toBeVisible()
    await page.reload()
    expect(fixture.requests).toHaveLength(1)
    await page.getByRole('button', { name: labels.recoverOperation }).click()

    const replayResponse = page.waitForResponse(
        (response) =>
            response.url().endsWith('/api/participant/registrations') && response.status() === 200,
    )
    await page.getByRole('button', { name: labels.retrySubmission }).click()
    const replay = await replayResponse
    expect(await replay.json()).toEqual(paidAccepted)
    await expect(page.getByText(labels.reservationExpired, { exact: true })).toBeVisible()
    await expect(page.getByText(labels.pendingPayment, { exact: true })).toHaveCount(0)
    await expect(page.getByText(labels.paidPending, { exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: labels.openApplication })).toHaveAttribute(
        'href',
        `/en/cabinet/registration-groups/${paidAccepted.groupId}`,
    )
    expect(fixture.statusRequests).toEqual([paidAccepted.groupId])
    expect(fixture.requests).toHaveLength(2)
    expect(fixture.requests[1]).toEqual(fixture.requests[0])
    expect(fixture.requests[0]?.key).toBeTruthy()
    expect(fixture.effectCount()).toBe(1)
    expect(
        await page.evaluate(
            (key) => JSON.parse(sessionStorage.getItem(key) ?? 'null'),
            participantOperationContextKey,
        ),
    ).toEqual({
        version: 1,
        status: 'accepted',
        ownerUserId: 'participant-one',
        eventId: paidAccepted.eventId,
        groupId: paidAccepted.groupId,
        key: fixture.requests[0]?.key,
    })

    await page.reload()
    await expect(page.getByText(labels.reservationExpired, { exact: true })).toBeVisible()
    expect(fixture.statusRequests).toEqual([paidAccepted.groupId, paidAccepted.groupId])
    expect(fixture.requests).toHaveLength(2)
    await page.getByRole('link', { name: labels.openApplication }).click()
    await expect(page).toHaveURL(`/en/cabinet/registration-groups/${paidAccepted.groupId}`)
    expect(fixture.requests).toHaveLength(2)
    await page.goBack()
    await expect(page.getByText(labels.reservationExpired, { exact: true })).toBeVisible()
    await page.getByRole('button', { name: labels.startNewRegistration }).click()
    expect(fixture.requests).toHaveLength(2)
    await expect(page.getByRole('textbox', { name: labels.name, exact: true })).toHaveValue('')
    const next = await fillRegistration(page)
    await next.form.getByRole('button', { name: labels.submit }).click()
    await expect(
        page.getByText('00000000-0000-4000-8000-000000000044', { exact: true }),
    ).toBeVisible()
    expect(fixture.requests).toHaveLength(3)
    expect(fixture.requests[2]?.key).toBeTruthy()
    expect(fixture.requests[2]?.key).not.toBe(fixture.requests[0]?.key)
    expect(fixture.requests[2]?.body).toEqual(fixture.requests[0]?.body)
    expect(fixture.effectCount()).toBe(2)
})

test('keeps an unknown current state separate from the creation snapshot and retries only GET', async ({
    page,
}) => {
    const fixture = await routeRecoveryApi(page, {
        registration: 'abort-once',
        snapshot: paidAccepted,
    })
    let finishStatus: (() => void) | undefined
    const delayedStatus = new Promise<void>((resolve) => {
        finishStatus = resolve
    })
    await page.route(
        '**/payment-status',
        async (route) => {
            await delayedStatus
            await route.fulfill({ status: 503, json: {} })
        },
        { times: 1 },
    )
    await page.goto('/en/events/catalog-one/registration')
    const { form, labels } = await fillRegistration(page)
    await form.getByRole('button', { name: labels.submit }).click()
    await expect(form.getByText(labels.submissionUnavailable, { exact: true })).toBeVisible()
    await form.getByRole('button', { name: labels.retrySubmission }).click()

    try {
        await expect(page.getByText(labels.readingCurrentState, { exact: true })).toBeVisible()
        await expect(page.getByText(labels.pendingPayment, { exact: true })).toHaveCount(0)
        await expect(page.getByRole('button', { name: labels.startNewRegistration })).toHaveCount(0)
    } finally {
        finishStatus?.()
    }

    await expect(page.getByText(labels.currentStateUnavailable, { exact: true })).toBeVisible()
    await expect(page.getByText(labels.reservationExpired, { exact: true })).toHaveCount(0)
    await expect(page.getByRole('button', { name: labels.startNewRegistration })).toHaveCount(0)
    expect(fixture.requests).toHaveLength(2)
    await page.getByRole('button', { name: labels.refreshCurrentState }).click()
    await expect(page.getByText(labels.reservationExpired, { exact: true })).toBeVisible()
    expect(fixture.requests).toHaveLength(2)
    expect(fixture.statusRequests).toEqual([paidAccepted.groupId])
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

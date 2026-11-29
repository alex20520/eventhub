import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const eventId = process.env.REAL_REGISTRATION_EVENT_ID ?? 'eventhub-demo'
const runId = process.env.REAL_REGISTRATION_RUN_ID ?? 'local'
const representativeEmail =
    process.env.REAL_REGISTRATION_REPRESENTATIVE_EMAIL ??
    'eventhub-real-representative@example.test'
const participantEmail =
    process.env.REAL_REGISTRATION_PARTICIPANT_EMAIL ??
    `eventhub-real-participant-${runId}@example.test`
const statePath =
    process.env.REAL_REGISTRATION_ACCEPTANCE_STATE ??
    'test-results/registration-real-acceptance.json'
const mailpitBaseURL = process.env.REAL_REGISTRATION_MAILPIT_URL ?? 'http://127.0.0.1:38025'

interface CapturedRequest {
    body: { eventId: string; participants: { email: string; name: string }[] }
    key: string
    ownerUserId: string
    rawBody: string
}

interface RegistrationResponse {
    amountMinor: number | string
    currency?: string | null
    eventId: string
    groupId: string
    holdExpiresAt: string | null
    seats: {
        amountMinor: number | string
        currency?: string | null
        participantName: string
        registrationId: string
        status: string
    }[]
}

async function registrationMessageCount(request: APIRequestContext) {
    const response = await request.get(`${mailpitBaseURL}/api/v1/messages?limit=100`)
    expect(response.ok()).toBe(true)
    const value = (await response.json()) as { messages?: { Subject?: string }[] }
    return (value.messages ?? []).filter((message) =>
        /registration confirmed|group confirmation/i.test(message.Subject ?? ''),
    ).length
}

test('confirms a free seat while delivery is paused and replays the exact BFF request once', async ({
    page,
}) => {
    const labels = getMessages('en')
    const captured: CapturedRequest[] = []
    const responses: RegistrationResponse[] = []
    let firstStatus: number | null = null

    page.on('request', (request) => {
        if (request.method() !== 'POST') {
            return
        }

        if (new URL(request.url()).pathname !== '/api/participant/registrations') {
            return
        }

        const rawBody = request.postData() ?? '{}'
        const body = JSON.parse(rawBody) as CapturedRequest['body']
        captured.push({
            body,
            key: request.headers()['idempotency-key'] ?? '',
            rawBody,
            ownerUserId: request.headers()['x-participant-owner-id'] ?? '',
        })
    })

    page.on('response', async (response) => {
        if (response.request().method() !== 'POST') {
            return
        }

        if (new URL(response.url()).pathname !== '/api/participant/registrations') {
            return
        }

        firstStatus ??= response.status()

        if (response.status() !== 200 && response.status() !== 201) {
            return
        }

        try {
            responses.push((await response.json()) as RegistrationResponse)
        } catch {
            // The response assertion below reports a malformed body.
        }
    })

    await page.goto(`/en/events/${eventId}/registration`)
    const form = page.getByRole('form', { name: labels.registration.title })
    await expect(form).toBeVisible()
    await form
        .getByRole('textbox', { name: labels.registration.name, exact: true })
        .fill('Mailpit Participant')
    await form
        .getByRole('textbox', { name: labels.registration.email, exact: true })
        .fill(participantEmail)
    await form.getByRole('button', { name: labels.registration.submit }).click()

    await expect(page.getByText(labels.registration.freeConfirmed, { exact: true })).toBeVisible()
    await expect(page.getByText(labels.registration.paidPending, { exact: true })).not.toBeVisible()
    await expect(
        page.getByText(labels.registration.pendingPayment, { exact: true }),
    ).not.toBeVisible()
    await expect(page.getByText(participantEmail, { exact: true })).not.toBeVisible()
    await expect
        .poll(() => firstStatus, {
            message: 'The original browser registration response did not arrive',
        })
        .toBe(201)
    await expect
        .poll(() => captured.length, {
            message: 'The browser did not call the real BFF registration route',
        })
        .toBe(1)
    await expect
        .poll(() => responses.length, {
            message: 'The real BFF did not return a registration response',
        })
        .toBe(1)

    const first = responses[0]
    const request = captured[0]
    expect(first).toBeDefined()
    expect(request).toBeDefined()

    if (first === undefined || request === undefined) {
        throw new Error('The registration response or request was not captured')
    }

    expect(first.eventId).toBe(eventId)
    expect(first.amountMinor).toBe(0)
    expect(first.holdExpiresAt).toBeNull()
    expect(first.currency ?? null).toBeNull()
    expect(first.seats).toHaveLength(1)
    expect(first.seats[0]?.status).toBe('confirmed')
    expect(first.seats[0]?.amountMinor).toBe(0)
    expect(first.seats[0]?.currency ?? null).toBeNull()
    expect(first.seats[0]?.participantName).toBe('Mailpit Participant')
    await expect(page.getByText(first.groupId, { exact: true })).toBeVisible()
    await expect(page.getByText(first.seats[0]!.registrationId, { exact: true })).toBeVisible()
    await expect(
        page.getByRole('status', { name: labels.registration.successTitle }),
    ).toContainText(labels.registration.confirmed)
    const success = page.getByRole('status', { name: labels.registration.successTitle })
    await expect(success.getByRole('timer')).toHaveCount(0)
    await expect(success.getByRole('button')).toHaveCount(0)
    await expect(success.getByRole('link')).toHaveCount(0)
    expect(request.body).toEqual({
        eventId,
        participants: [{ name: 'Mailpit Participant', email: participantEmail }],
    })
    expect(request.key).toMatch(
        /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i,
    )
    expect(request.ownerUserId).toMatch(
        /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i,
    )

    const beforeReplayMessages = await registrationMessageCount(page.request)
    expect(beforeReplayMessages).toBe(0)

    const replay = await page.request.post('/api/participant/registrations', {
        data: request.rawBody,
        headers: {
            'Content-Type': 'application/json',
            'Idempotency-Key': request.key,
            'X-Participant-Owner-Id': request.ownerUserId,
            Origin: new URL(page.url()).origin,
        },
    })
    expect(replay.status()).toBe(200)
    const replayBody = (await replay.json()) as RegistrationResponse
    expect(replayBody).toEqual(first)
    await expect(page.getByText(first.groupId, { exact: true })).toBeVisible()
    await expect(page.getByText(first.seats[0]!.registrationId, { exact: true })).toBeVisible()
    expect(await registrationMessageCount(page.request)).toBe(beforeReplayMessages)

    await test.step('write only synthetic identifiers for the post-run checks', async () => {
        const state = {
            eventId,
            groupId: first.groupId,
            seatIds: first.seats.map((seat) => seat.registrationId),
            participantEmail,
            participantName: 'Mailpit Participant',
            representativeEmail,
        }
        const { writeFile } = await import('node:fs/promises')
        await writeFile(statePath, `${JSON.stringify(state, null, 2)}\n`, 'utf8')
    })
})

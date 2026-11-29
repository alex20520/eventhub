import type { APIRequestContext } from '@playwright/test'

import { readFile } from 'node:fs/promises'

import { expect, test } from '@playwright/test'

const mailpitBaseURL = process.env.REAL_REGISTRATION_MAILPIT_URL ?? 'http://127.0.0.1:38025'
const statePath =
    process.env.REAL_REGISTRATION_ACCEPTANCE_STATE ??
    'test-results/registration-real-acceptance.json'

interface AcceptanceState {
    eventId: string
    groupId: string
    participantEmail: string
    participantName: string
    representativeEmail: string
    seatIds: string[]
}

interface MailpitMessage {
    ID?: string
    Subject?: string
    To?: { Address?: string }[]
}

interface MailpitDetail {
    Subject?: string
    Text?: string
    To?: { Address?: string }[]
}

async function listMessages(request: APIRequestContext) {
    const response = await request.get(`${mailpitBaseURL}/api/v1/messages?limit=100`)
    expect(response.ok()).toBe(true)
    const value = (await response.json()) as { messages?: MailpitMessage[] }
    expect(Array.isArray(value.messages)).toBe(true)
    return value.messages ?? []
}

test('verifies participant confirmation and representative summary in the real Mailpit instance', async ({
    baseURL,
    page,
    request,
}) => {
    if (baseURL === undefined) {
        throw new Error('The dedicated acceptance requires a frontend base URL')
    }

    const state = JSON.parse(await readFile(statePath, 'utf8')) as AcceptanceState

    try {
        const deadline = Date.now() + 30_000
        let messages: MailpitMessage[] = []

        while (Date.now() < deadline) {
            messages = await listMessages(request)
            const registrationMessages = messages.filter((message) =>
                /registration confirmed|group confirmation/i.test(message.Subject ?? ''),
            )

            if (registrationMessages.length === 2) {
                break
            }

            await new Promise<void>((resolve) => {
                setTimeout(resolve, 250)
            })
        }

        const registrationMessages = messages.filter((message) =>
            /registration confirmed|group confirmation/i.test(message.Subject ?? ''),
        )
        expect(registrationMessages).toHaveLength(2)

        const details = new Map<string, MailpitDetail>()

        for (const message of registrationMessages) {
            expect(message.ID).toBeTruthy()

            if (message.ID === undefined) {
                throw new Error('Mailpit registration message has no ID')
            }

            const response = await request.get(`${mailpitBaseURL}/api/v1/message/${message.ID}`)
            expect(response.ok()).toBe(true)
            details.set(message.ID, (await response.json()) as MailpitDetail)
        }

        const participant = [...details.values()].find((detail) =>
            detail.To?.some(
                (recipient) =>
                    recipient.Address?.toLowerCase() === state.participantEmail.toLowerCase(),
            ),
        )
        const representative = [...details.values()].find((detail) =>
            detail.To?.some(
                (recipient) =>
                    recipient.Address?.toLowerCase() === state.representativeEmail.toLowerCase(),
            ),
        )

        expect(participant?.Subject).toMatch(/registration confirmed/i)
        const { participantName } = state
        expect(participantName).toBeTruthy()
        expect(participant?.Text).toContain(participantName)
        expect(participant?.Text).toContain(state.groupId)
        expect(participant?.Text).toContain(state.seatIds[0])
        expect(representative?.Subject).toMatch(/group confirmation/i)
        expect(representative?.Text).toContain(participantName)
        expect(representative?.Text).toContain(state.groupId)

        const finalMessages = await listMessages(request)
        expect(
            finalMessages.filter((message) =>
                /registration confirmed|group confirmation/i.test(message.Subject ?? ''),
            ),
        ).toHaveLength(2)
    } finally {
        const revoke = await page.request.delete('/api/participant/session', {
            headers: { Origin: new URL(baseURL).origin },
        })
        expect(revoke.status()).toBe(204)
        // This independent context still has the original cookie, proving
        // server-side revocation rather than only local cookie removal.
        const originalSession = await request.get('/api/participant/session')
        expect(originalSession.status()).toBe(401)
    }
})

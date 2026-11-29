import type { APIRequestContext, Page } from '@playwright/test'

import { stat, writeFile } from 'node:fs/promises'
import path from 'node:path'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const eventId = process.env.REAL_REGISTRATION_EVENT_ID ?? 'eventhub-demo'
const representativeEmail =
    process.env.REAL_REGISTRATION_REPRESENTATIVE_EMAIL ??
    'eventhub-real-representative@example.test'
const mailpitBaseURL = process.env.REAL_REGISTRATION_MAILPIT_URL ?? 'http://127.0.0.1:38025'
const storageStatePath = process.env.REAL_REGISTRATION_STORAGE_STATE

interface MailpitMessage {
    ID?: string
    Subject?: string
    To?: { Address?: string }[]
}

interface MailpitListing {
    messages?: MailpitMessage[]
    total?: number
}

function messagesFromListing(value: unknown): MailpitMessage[] {
    if (Array.isArray(value) && value.every((item) => typeof item === 'object' && item !== null)) {
        return value
    }

    if (typeof value === 'object' && value !== null && 'messages' in value) {
        const { messages } = value as MailpitListing

        if (Array.isArray(messages)) {
            return messages
        }
    }

    throw new Error('Mailpit list response did not contain a messages array')
}

async function findLoginMessage(request: APIRequestContext) {
    const deadline = Date.now() + 20_000

    while (Date.now() < deadline) {
        const response = await request.get(`${mailpitBaseURL}/api/v1/messages?limit=100`)
        expect(response.ok()).toBe(true)
        const messages = messagesFromListing(await response.json())
        const message = messages.find((item) =>
            item.To?.some(
                (recipient) =>
                    recipient.Address?.toLowerCase() === representativeEmail.toLowerCase(),
            ),
        )

        if (message?.ID !== undefined) {
            return message
        }

        await new Promise<void>((resolve) => {
            setTimeout(resolve, 250)
        })
    }

    throw new Error('Timed out waiting for the real login-code message in Mailpit')
}

async function readLoginCode(request: APIRequestContext, messageId: string) {
    const response = await request.get(`${mailpitBaseURL}/api/v1/message/${messageId}`)
    expect(response.ok()).toBe(true)
    const detail = (await response.json()) as { Text?: unknown }
    const text = typeof detail.Text === 'string' ? detail.Text : ''
    const match = /\b\d{6}\b/.exec(text)

    if (match === null) {
        throw new Error('The selected Mailpit message did not contain a six-digit login code')
    }

    return match[0]
}

async function waitForRegistrationPage(page: Page) {
    const labels = getMessages('en')
    await expect(page).toHaveURL(`/en/events/${eventId}/registration`)
    await expect(page.locator('html')).toHaveAttribute('lang', 'en')
    await expect(page.getByRole('form', { name: labels.registration.title })).toBeVisible()
}

test('uses a real Mailpit code and returns to the original localized event registration URL', async ({
    page,
    request,
}) => {
    if (storageStatePath === undefined) {
        throw new Error('Use the acceptance runner to provide private temporary storage state')
    }

    const directory = await stat(path.dirname(storageStatePath))
    const storageFile = await stat(storageStatePath)
    expect(directory.mode & 0o777).toBe(0o700)
    expect(storageFile.mode & 0o777).toBe(0o600)
    const labels = getMessages('en')
    await page.goto(`/en/events/${eventId}/registration`)
    await expect(page.getByRole('textbox', { name: labels.auth.email })).toBeVisible()
    await page.getByRole('textbox', { name: labels.auth.email }).fill(representativeEmail)
    await page.getByRole('button', { name: labels.auth.sendCode }).click()
    await expect(page.getByRole('textbox', { name: labels.auth.code })).toBeVisible()

    const message = await findLoginMessage(request)
    const code = await readLoginCode(request, message.ID!)
    await page.getByRole('textbox', { name: labels.auth.code }).fill(code)
    await page.getByRole('button', { name: labels.auth.verifyCode }).click()
    await waitForRegistrationPage(page)

    const state = await page.context().storageState()
    await writeFile(storageStatePath, JSON.stringify(state), { mode: 0o600 })
    const savedStorage = await stat(storageStatePath)
    expect(savedStorage.mode & 0o777).toBe(0o600)
})

import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'
import { zMyRegistrationGroupResponse } from '@repo/api/schemas'

import { getMessages } from '#/i18n/messages'

import { readLoginCode } from './login-code'

const labels = getMessages('en')

export async function login(page: Page, path: string, email: string) {
    await page.goto(path, { waitUntil: 'domcontentloaded' })
    await page.getByRole('textbox', { name: labels.auth.email }).fill(email)
    await page.getByRole('textbox', { name: labels.auth.email }).press('Enter')
    const code = page.getByRole('textbox', { name: labels.auth.code })
    await expect(code).toBeVisible()
    await code.fill(await readLoginCode(page, email))
    await code.press('Enter')
    await expect(page).toHaveURL(path)
}

export async function fillGroup(page: Page, author: string, colleague: string) {
    const form = page.getByRole('form', { name: labels.registration.title })
    await form.getByText(labels.registration.group, { exact: true }).click()
    const names = form.getByRole('textbox', { name: labels.registration.name, exact: true })
    const emails = form.getByRole('textbox', { name: labels.registration.email, exact: true })
    await names.first().fill('Representative')
    await emails.first().fill(author)
    await form.getByRole('button', { name: labels.registration.add }).click()
    await names.nth(1).fill('Invited colleague')
    await emails.nth(1).fill(colleague)
}

export async function groupReader(page: Page, groupId: string) {
    const session = await page.request.get('/api/participant/session')
    const { user } = (await session.json()) as { user: { id: string } }

    return async function group() {
        const response = await page.request.get(
            `/api/participant/event-registrations/${groupId}?locale=en`,
            {
                headers: { 'x-participant-owner-id': user.id },
            },
        )
        expect(response.status()).toBe(200)
        return zMyRegistrationGroupResponse.parse(await response.json()).group
    }
}

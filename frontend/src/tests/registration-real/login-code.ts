import type { Page } from '@playwright/test'

import { expect } from '@playwright/test'

export async function readLoginCode(page: Page, email: string) {
    const mailpit = process.env.REAL_REGISTRATION_MAILPIT_URL

    if (mailpit === undefined) {
        throw new Error('Для чтения кода укажите REAL_REGISTRATION_MAILPIT_URL')
    }

    let loginCode = ''
    await expect
        .poll(
            async () => {
                const list = await page.request.get(`${mailpit}/api/v1/search`, {
                    params: { query: `to:${email}` },
                })
                const listing = (await list.json()) as {
                    messages: { ID: string; Subject: string }[]
                }
                const id = listing.messages.find((item) =>
                    /login code|код входа|код для входа/i.test(item.Subject),
                )?.ID

                if (id !== undefined) {
                    const message = await page.request.get(`${mailpit}/api/v1/message/${id}`)
                    const detail = (await message.json()) as { Text: string }
                    loginCode = /\b\d{6}\b/.exec(detail.Text)?.[0] ?? ''
                }
                return loginCode.length
            },
            { timeout: 20_000 },
        )
        .toBe(6)
    return loginCode
}

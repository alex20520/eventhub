import type { BrowserContext, Request } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'
import { participantOperationContextKey } from '#/modules/participant-session/operation-context'

// Real BFF + generated SDK + fixture Identity API, without shared DB/Mailpit.
test.use({ baseURL: 'http://localhost:3101', viewport: { width: 1280, height: 900 } })
test.setTimeout(60_000)

const baseURL = 'http://localhost:3101'
const cookie = 'eventhub-participant-session'
const ownerA = '019b1000-0000-7000-8000-000000000001'
const ownerB = '019b1000-0000-7000-8000-000000000002'
const recoveryKey = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'
const body = {
    eventId: 'catalog-one',
    participants: [{ name: 'Original A', email: 'original-a@example.test' }],
}

async function switchCookie(context: BrowserContext, token: string) {
    await context.addCookies([
        { name: cookie, value: token, url: baseURL, httpOnly: true, sameSite: 'Lax' },
    ])
}

// oxlint-disable-next-line vitest/prefer-each -- Playwright declares tests with a loop, not Vitest test.each.
for (const scenario of ['draft', 'unknown-outcome recovery'] as const) {
    test(`${scenario}: delayed GET A cannot authorize POST or exact replay under cookie B`, async ({
        context,
        page,
    }) => {
        const labels = getMessages('en').registration
        await switchCookie(context, 'private-owner-one')
        let holdPreflight = false
        let releasePreflight: () => void = () => undefined
        let markCaptured: () => void = () => undefined
        const gate = new Promise<void>((resolve) => {
            releasePreflight = resolve
        })
        const captured = new Promise<void>((resolve) => {
            markCaptured = resolve
        })
        const posts: Request[] = []
        const deletes: Request[] = []
        page.on('request', (request) => {
            if (
                request.method() === 'POST' &&
                request.url().endsWith('/api/participant/registrations')
            ) {
                posts.push(request)
            }

            if (request.method() === 'DELETE') {
                deletes.push(request)
            }
        })
        await page.route('**/api/participant/session', async (route) => {
            const response = await route.fetch()

            if (holdPreflight) {
                holdPreflight = false
                expect((await response.json()) as unknown).toMatchObject({
                    user: { id: ownerA },
                })
                markCaptured()
                await gate
            }

            await route.fulfill({ response })
        })

        if (scenario === 'unknown-outcome recovery') {
            await page.addInitScript(
                ({ key, operation }) => {
                    sessionStorage.setItem(key, JSON.stringify(operation))
                },
                {
                    key: participantOperationContextKey,
                    operation: {
                        version: 1,
                        status: 'pending',
                        ownerUserId: ownerA,
                        eventId: body.eventId,
                        key: recoveryKey,
                        body,
                    },
                },
            )
        }

        await page.goto('/en/events/catalog-one/registration')
        const form = page.getByRole('form', { name: labels.title })
        await expect(form).toBeVisible()

        if (scenario === 'unknown-outcome recovery') {
            await form.getByRole('button', { name: labels.recoverOperation }).click()
        } else {
            await form.getByRole('textbox', { name: labels.name, exact: true }).fill('Original A')
            await form
                .getByRole('textbox', { name: labels.email, exact: true })
                .fill('original-a@example.test')
        }

        holdPreflight = true
        await form
            .getByRole('button', {
                name: scenario === 'draft' ? labels.submit : labels.retrySubmission,
            })
            .click()
        await captured
        const saved = await page.evaluate(
            (key) => JSON.parse(sessionStorage.getItem(key)!) as { body: unknown; key: string },
            participantOperationContextKey,
        )
        await switchCookie(context, 'private-owner-two')
        const refused = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                response.url().endsWith('/api/participant/registrations'),
        )
        releasePreflight()
        const response = await refused
        expect(response.status()).toBe(409)
        expect(await response.json()).toEqual({ error: { code: 'participant_owner_mismatch' } })
        expect(response.headers()['cache-control']).toBe('no-store')
        expect(response.headers()['set-cookie']).toBeUndefined()
        await expect(form.getByRole('textbox', { name: labels.name, exact: true })).toHaveValue('')
        await expect(form.getByRole('textbox', { name: labels.email, exact: true })).toHaveValue('')
        expect(posts).toHaveLength(1)
        expect(posts[0]?.postData()).toBe(JSON.stringify(saved.body))
        expect(posts[0]?.headers()['idempotency-key']).toBe(saved.key)
        expect(posts[0]?.headers()['x-participant-owner-id']).toBe(ownerA)
        expect(deletes).toHaveLength(0)
        expect(
            await page.evaluate(
                (key) => sessionStorage.getItem(key),
                participantOperationContextKey,
            ),
        ).toBeNull()
        const currentSession = await context.request.get('/api/participant/session')
        expect(currentSession.status()).toBe(200)
        expect(await currentSession.json()).toMatchObject({ user: { id: ownerB } })
    })
}

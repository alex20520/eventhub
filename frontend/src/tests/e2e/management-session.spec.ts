import { expect as playwrightExpect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const expect = playwrightExpect.configure({ timeout: 30_000 })
const baseURL = process.env.CATALOG_TEST_URL ?? 'http://localhost:3101'
test.use({ baseURL })

test('выход в соседней вкладке скрывает список, старый GET и Back не возвращают участников', async ({
    context,
    page,
}) => {
    test.setTimeout(90_000)
    const labels = getMessages('en')
    const cookie = {
        name: 'eventhub-participant-session',
        url: baseURL,
        httpOnly: true,
        sameSite: 'Lax' as const,
    }
    await context.addCookies([{ ...cookie, value: 'cabinet-owner' }])
    const path = '/en/organizer/events/cabinet-event/participants'
    await page.goto(path)
    const seat = page.getByText('Management participant', { exact: false })
    await expect(seat).toBeVisible()
    const other = await context.newPage()
    await other.goto('/en/cabinet')
    const ready = Promise.withResolvers<undefined>()
    const resume = Promise.withResolvers<undefined>()
    await page.route('**/api/participant/management-events/**', async (route) => {
        const response = await route.fetch()
        ready.resolve(undefined)
        await resume.promise
        await route.fulfill({ response })
    })
    await page.getByRole('button', { name: labels.management.refreshParticipants }).click()
    await ready.promise

    try {
        await other.getByRole('button', { name: labels.shell.accountMenu }).click()
        await other.getByRole('menuitem', { name: labels.auth.signOut }).click()
        await expect(page.getByRole('main').getByText(labels.auth.signedOut)).toBeVisible()
        await expect(seat).toHaveCount(0)
    } finally {
        resume.resolve(undefined)
    }

    await other.goto('/en/auth?returnTo=%2Fen%2Fcabinet')
    await other.getByRole('textbox', { name: labels.auth.email }).fill('cabinet-b@example.test')
    await other.getByRole('button', { name: labels.auth.sendCode }).click()
    await other.getByRole('textbox', { name: labels.auth.code }).fill('012345')
    await other.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect(
        other.getByRole('main').getByText('Cabinet event B', { exact: true }),
    ).toBeVisible()
    await expect(seat).toHaveCount(0)
    await page.goto(path)
    await expect(page.getByText(labels.management.forbidden)).toBeVisible()
    await page.goto('/en')
    await page.goBack()
    await expect(page.getByText(labels.management.forbidden)).toBeVisible()
    await expect(seat).toHaveCount(0)
})

test('Back после отзыва назначения скрывает участников до проверки той же сессии', async ({
    context,
    page,
    request,
}) => {
    test.setTimeout(90_000)
    const token = `cabinet-assignment-${crypto.randomUUID()}`
    const labels = getMessages('en')
    const fixture = `http://127.0.0.1:4101/fixtures/assignment/${token}`
    await context.addCookies([
        { name: 'eventhub-participant-session', value: token, url: baseURL, httpOnly: true },
    ])
    const path = '/en/organizer/events/cabinet-event/participants'
    await page.goto(path)
    const seat = page.getByText('Management participant', { exact: false })
    await expect(seat).toBeVisible()
    await page.getByRole('main').getByRole('link', { name: labels.cabinet.back }).click()
    await expect(page).toHaveURL('/en/cabinet')
    const revoked = await request.post(fixture)
    expect(revoked.ok()).toBe(true)
    const pending = Promise.withResolvers<undefined>()
    const release = Promise.withResolvers<undefined>()
    await page.route('**/en/organizer/events/cabinet-event/participants**', async (route) => {
        const response = await route.fetch()
        pending.resolve(undefined)
        await release.promise
        await route.fulfill({ response })
    })
    try {
        await page.evaluate((target) => {
            const watch = () => {
                // oxlint-disable-next-line unicorn/prefer-dom-node-text-content -- Проверяем видимый текст, пропуская скрытые Activity.
                if (
                    location.pathname === target &&
                    document.body.innerText.includes('Management participant')
                ) {
                    document.body.dataset.staleParticipant = 'visible'
                    return
                }
                requestAnimationFrame(watch)
            }
            requestAnimationFrame(watch)
            history.back()
        }, path)
        await pending.promise
        await expect(seat).toBeHidden()
        await expect(page.getByText(labels.management.forbidden)).toBeHidden()
        release.resolve(undefined)
        await expect(page.getByText(labels.management.forbidden)).toBeVisible()
        await expect(seat).toBeHidden()
        await expect(page.locator('body')).not.toHaveAttribute('data-stale-participant', 'visible')
    } finally {
        release.resolve(undefined)
        await request.delete(fixture)
    }
})

test('из административной карточки возвращается выбранный набор статусов и страница', async ({
    context,
    page,
}) => {
    test.setTimeout(90_000)
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            url: baseURL,
            value: 'cabinet-management-admin',
            httpOnly: true,
        },
    ])
    const list = '/en/admin/events/cabinet-event/participants?status=confirmed%2Cexpired&page=2'
    const id = '019b1000-0000-7000-8000-000000000003'
    await page.goto(list)
    await page.getByRole('link', { name: id }).click()
    await expect(page).toHaveURL(new RegExp(`/admin/registrations/${id}\\?`), { timeout: 30_000 })
    const refresh = page.getByRole('button', { name: getMessages('en').cabinet.place.refresh })
    const refreshed = page.waitForResponse(response => response.url().includes(`/management-registrations/${id}/history?`))
    await refresh.click()
    expect((await refreshed).status()).toBe(200)
    await page
        .getByRole('link', { name: getMessages('en').management.participants, exact: true })
        .click()
    await expect(page).toHaveURL(list, { timeout: 30_000 })
    await expect(page.getByRole('link', { name: id })).toBeVisible()
})

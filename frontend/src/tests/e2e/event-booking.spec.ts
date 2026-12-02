import type { BrowserContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

const seatId = '019b1000-0000-7000-8000-000000000003'
const ownerId = '019b1000-0000-7000-8000-000000000001'
test.setTimeout(60_000)

async function setSession(context: BrowserContext, value: string) {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value,
            url: 'http://localhost:3101',
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
}

// oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
for (const locale of ['ru', 'en'] as const) {
    // oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
    for (const mobile of [false, true]) {
        test(`собственное подтверждение при отсутствии мест: ${locale}, mobile=${String(mobile)}`, async ({
            context,
            page,
        }) => {
            if (mobile) {
                await page.setViewportSize({ width: 390, height: 844 })
            }

            await setSession(context, 'cabinet-own-confirmed')
            const requests: string[] = []
            page.on('request', (request) => requests.push(request.url()))
            await page.goto(`/${locale}/events/catalog-closed`)
            const label = getMessages(locale).booking
            const link = page
                .getByRole('link', {
                    name: `${label.registered}. ${label.openOwnBooking}`,
                    exact: true,
                })
                .filter({ visible: true })
                .first()
            await expect(link).toBeVisible()
            await expect(link).toHaveAttribute('href', `/${locale}/cabinet/registrations/${seatId}`)
            await expect(page.getByRole('link', { name: label.register, exact: true })).toHaveCount(
                0,
            )
            await expect(
                page.getByRole('link', { name: label.registerColleagues, exact: true }),
            ).toHaveCount(0)
            expect(requests.some((url) => url.includes('/api/participant/registrations?'))).toBe(
                false,
            )
            const response = await page.request.get(
                '/api/participant/events/catalog-closed/registration',
                { headers: { 'x-participant-owner-id': ownerId } },
            )
            expect(response.status()).toBe(200)
            expect(response.headers()['cache-control']).toBe('no-store')
            expect(await response.json()).toEqual({
                registration: { registrationId: seatId, status: 'confirmed', holdExpiresAt: null },
            })
        })
    }

    test(`активная бронь и переход в групповой режим: ${locale}`, async ({ context, page }) => {
        await setSession(context, 'cabinet-own-pending')
        await page.goto(`/${locale}/events/catalog-one`)
        const labels = getMessages(locale)
        await expect(page.getByRole('link', { name: labels.booking.reserved })).toBeVisible()
        await page.getByRole('link', { name: labels.booking.registerColleagues }).click()
        await expect(page).toHaveURL(`/${locale}/events/catalog-one/registration?mode=group`)
        await expect(
            page.getByRole('radio', { name: labels.registration.group, exact: true }),
        ).toBeChecked()
        await expect(page.getByRole('button', { name: labels.registration.add })).toBeVisible()
    })
}

test('обычный гость проходит вход и сохраняет групповой режим', async ({ page }) => {
    await page.goto('/en/events/catalog-one')
    const labels = getMessages('en')
    await expect(
        page.getByRole('link', { name: labels.booking.register, exact: true }),
    ).toBeVisible({ timeout: 15_000 })
    await page.getByRole('link', { name: labels.booking.registerColleagues }).click()
    await page.getByRole('textbox', { name: labels.auth.email }).fill('cabinet-b@example.test')
    await page.getByRole('button', { name: labels.auth.sendCode }).click()
    await page.getByRole('textbox', { name: labels.auth.code }).fill('123456')
    await page.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect(
        page.getByRole('radio', { name: labels.registration.group, exact: true }),
    ).toBeChecked()
})

test('ошибка приватного чтения не означает отсутствие места, коллеги доступны', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-error')
    await page.goto('/ru/events/catalog-one')
    const labels = getMessages('ru').booking
    await expect(
        page.getByText(labels.readFailed, { exact: true }).filter({ visible: true }),
    ).toBeVisible()
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: labels.registerColleagues })).toBeVisible()
    await expect(page.getByText('private@example.test')).toHaveCount(0)
    await setSession(context, 'cabinet-own-confirmed')
    await page.getByRole('button', { name: labels.retry }).click()
    await expect(page.getByRole('link', { name: labels.registered })).toBeVisible()
})

test('смена сессии скрывает старую ссылку и не принимает запоздалый ответ', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-confirmed')
    await page.goto('/en/events/catalog-one')
    const labels = getMessages('en').booking
    await expect(page.getByRole('link', { name: labels.registered })).toBeVisible()
    await setSession(context, 'cabinet-owner-b')
    await page.evaluate(() => globalThis.dispatchEvent(new Event('focus')))
    await expect(page.getByRole('link', { name: labels.registered })).toHaveCount(0)
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toBeVisible()
    let release: () => void = () => undefined
    const delayed = new Promise<void>((resolve) => {
        release = resolve
    })
    await page.route('**/api/participant/events/*/registration', async (route) => {
        await delayed
        await route.fulfill({
            json: {
                registration: { registrationId: seatId, status: 'confirmed', holdExpiresAt: null },
            },
        })
    })
    const request = page.waitForRequest('**/api/participant/events/*/registration')
    await page.evaluate(() => globalThis.dispatchEvent(new Event('focus')))
    await request
    await context.clearCookies()
    await page.evaluate(() =>
        globalThis.dispatchEvent(
            new CustomEvent('eventhub-participant-session-change', {
                detail: { change: { status: 'signedOut' } },
            }),
        ),
    )
    release()
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: labels.registered })).toHaveCount(0)
})

test('бронь исчезает после срока и доступна повторная запись', async ({ context, page }) => {
    await setSession(context, 'cabinet-own-pending')
    await page.clock.install()
    let reads = 0
    const deadline = await page.evaluate(() =>
        new Date(Math.floor(Date.now() / 1000) * 1000 + 60_000).toISOString(),
    )
    await page.route('**/api/participant/events/*/registration', async (route) => {
        reads += 1
        await route.fulfill({
            headers: { Date: new Date(Date.parse(deadline) - 60_000).toUTCString() },
            json: {
                registration:
                    reads === 1
                        ? {
                              registrationId: seatId,
                              status: 'pending_payment',
                              holdExpiresAt: deadline,
                          }
                        : null,
            },
        })
    })
    await page.goto('/ru/events/catalog-one')
    const labels = getMessages('ru').booking
    await expect(page.getByRole('link', { name: labels.reserved })).toBeVisible()
    await page.clock.pauseAt(new Date((await page.evaluate(() => Date.now())) + 1))
    await page.clock.runFor(50_000)
    await expect(page.getByRole('link', { name: labels.reserved })).toBeVisible()
    await page.clock.runFor(10_000)
    await expect(page.getByRole('link', { name: labels.reserved })).toHaveCount(0)
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toBeVisible()
})

test('при опережающих часах устройства сохраняет подтверждённую сервером бронь', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-pending')
    const deadline = new Date(Date.now() - 60_000).toISOString()
    await page.route('**/api/participant/events/*/registration', async (route) =>
        route.fulfill({
            headers: { Date: new Date(Date.parse(deadline) - 60_000).toUTCString() },
            json: {
                registration: {
                    registrationId: seatId,
                    status: 'pending_payment',
                    holdExpiresAt: deadline,
                },
            },
        }),
    )
    await page.goto('/ru/events/catalog-one')
    await expect(page.getByRole('link', { name: getMessages('ru').booking.reserved })).toBeVisible()
})

test('Back через Activity скрывает ID прежнего владельца до задержанной проверки B', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-confirmed')
    await page.goto('/en/events/catalog-one')
    const labels = getMessages('en').booking
    await expect(page.getByRole('link', { name: labels.registered })).toBeVisible()
    await page.locator('article > nav a').first().click()
    await expect(page).toHaveURL('http://localhost:3101/en')
    await setSession(context, 'cabinet-owner-b')
    let release: () => void = () => undefined
    const gate = new Promise<void>((resolve) => {
        release = resolve
    })
    let reads = 0
    await page.route('**/api/participant/session', async (route) => {
        reads += 1
        await gate
        await route.continue()
    })
    await page.evaluate((id) => {
        const probe = { leaked: false, frames: 0 }
        Object.assign(globalThis, { bookingBackProbe: probe })

        const inspect = () => {
            if (location.pathname.endsWith('/events/catalog-one')) {
                probe.frames += 1

                for (const link of document.querySelectorAll(`a[href*="${id}"]`)) {
                    if (link.getClientRects().length > 0) {
                        probe.leaked = true
                    }
                }
            }

            requestAnimationFrame(inspect)
        }

        requestAnimationFrame(inspect)
    }, seatId)
    await page.goBack({ waitUntil: 'commit' })
    await expect.poll(() => reads).toBeGreaterThan(0)
    await expect
        .poll(async () =>
            page.evaluate(
                () =>
                    (globalThis as typeof globalThis & { bookingBackProbe: { frames: number } })
                        .bookingBackProbe.frames,
            ),
        )
        .toBeGreaterThan(5)
    expect(
        await page.evaluate(
            () =>
                (globalThis as typeof globalThis & { bookingBackProbe: { leaked: boolean } })
                    .bookingBackProbe.leaked,
        ),
    ).toBe(false)
    await expect(page.locator(`a[href*="${seatId}"]`)).toHaveCount(0)
    release()
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toBeVisible()
})

// oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
for (const shift of [-3_600_000, 3_600_000]) {
    test(`серверный срок и монотонный таймер при сдвиге Date на ${shift}`, async ({
        context,
        page,
    }) => {
        await setSession(context, 'cabinet-own-pending')
        const serverNow = new Date('2030-01-01T12:00:00Z')
        await page.clock.install({ time: new Date(serverNow.getTime() + shift) })
        let reads = 0
        await page.route('**/api/participant/events/*/registration', async (route) => {
            reads += 1
            await route.fulfill({
                headers: { Date: serverNow.toUTCString() },
                json: {
                    registration:
                        reads === 1
                            ? {
                                  registrationId: seatId,
                                  status: 'pending_payment',
                                  holdExpiresAt: new Date(
                                      serverNow.getTime() + 60_000,
                                  ).toISOString(),
                              }
                            : null,
                },
            })
        })
        await page.goto('/en/events/catalog-one')
        const labels = getMessages('en').booking
        await expect(page.getByRole('link', { name: labels.reserved })).toBeVisible()
        await page.clock.pauseAt(new Date((await page.evaluate(() => Date.now())) + 1))
        await page.clock.runFor(25_000)
        await page.clock.setSystemTime(new Date(serverNow.getTime() - shift * 2))
        await page.clock.runFor(25_000)
        expect(reads).toBe(1)
        await expect(page.getByRole('link', { name: labels.reserved })).toBeVisible()
        await page.clock.runFor(10_000)
        await expect.poll(() => reads).toBe(2)
        await expect(page.getByRole('link', { name: labels.register, exact: true })).toBeVisible()
    })
}

test('гостевой 401 позволяет обнаружить вход в соседней вкладке', async ({ context, page }) => {
    await page.goto('/en/events/catalog-one')
    const labels = getMessages('en')
    await expect(
        page.getByRole('link', { name: labels.booking.register, exact: true }),
    ).toBeVisible()
    const other = await context.newPage()
    await other.goto('/en/events/catalog-one/registration')
    await other.getByRole('textbox', { name: labels.auth.email }).fill('cabinet-b@example.test')
    await other.getByRole('button', { name: labels.auth.sendCode }).click()
    await other.getByRole('textbox', { name: labels.auth.code }).fill('123456')
    await other.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect(other.getByRole('form', { name: labels.registration.title })).toBeVisible({
        timeout: 15_000,
    })
    // У вошедшего B есть собственное место; cookie получена настоящим BFF входа.
    await page.route('**/api/participant/events/*/registration', async (route) =>
        route.fulfill({
            json: {
                registration: { registrationId: seatId, status: 'confirmed', holdExpiresAt: null },
            },
        }),
    )
    await page.bringToFront()
    await page.evaluate(() => globalThis.dispatchEvent(new Event('focus')))
    await expect(page.getByRole('link', { name: labels.booking.registered })).toBeVisible()
    await expect(page.getByRole('button', { name: labels.shell.accountMenu })).toBeVisible()
    await other.close()
})

test('незавершённый выход запрещает чтение даже с новой cookie и фокусом', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-confirmed')
    await page.goto('/en/events/catalog-one')
    const labels = getMessages('en')
    await expect(page.getByRole('link', { name: labels.booking.registered })).toBeVisible()
    await page.route('**/api/participant/session', async (route) =>
        route.request().method() === 'DELETE' ? route.abort() : route.continue(),
    )
    await page.getByRole('button', { name: labels.shell.accountMenu, exact: true }).click()
    await page.getByRole('menuitem', { name: labels.auth.signOut }).click()
    await expect
        .poll(async () =>
            page.evaluate(() => sessionStorage.getItem('eventhub-participant-access-disabled')),
        )
        .toBe('revokeUnconfirmed')
    let reads = 0
    page.on('request', (request) => {
        if (request.url().endsWith('/api/participant/session') && request.method() === 'GET') {
            reads += 1
        }
    })
    await setSession(context, 'cabinet-owner-b')
    await page.evaluate(() => globalThis.dispatchEvent(new Event('focus')))
    await expect(page.getByRole('link', { name: labels.booking.registered })).toHaveCount(0)
    await page.waitForTimeout(200)
    expect(reads).toBe(0)
})

const operationKey = '12345678-1234-4234-8234-123456789012'

async function seedRecovery(
    page: import('@playwright/test').Page,
    status: 'accepted' | 'conflict' | 'pending',
) {
    await page.addInitScript(
        ({ key, ownerId: owner, savedStatus }) => {
            sessionStorage.setItem(
                'eventhub-participant-operation',
                JSON.stringify({
                    version: 1,
                    ownerUserId: owner,
                    key,
                    eventId: 'catalog-one',
                    status: savedStatus,
                    ...(savedStatus === 'accepted'
                        ? { groupId: 'accepted-group' }
                        : {
                              body: {
                                  eventId: 'catalog-one',
                                  participants: [
                                      { name: 'Colleague', email: 'colleague@example.test' },
                                  ],
                              },
                          }),
                }),
            )
        },
        { ownerId, key: operationKey, savedStatus: status },
    )
}

test('явный group после принятой заявки открывает новую форму', async ({ context, page }) => {
    await setSession(context, 'cabinet-own-confirmed')
    await seedRecovery(page, 'accepted')
    await page.goto('/en/events/catalog-one/registration?mode=group')
    const labels = getMessages('en').registration
    await expect(page.getByRole('radio', { name: labels.group, exact: true })).toBeChecked()
    await expect(page.getByRole('button', { name: labels.add })).toBeEnabled()
    await expect(page.getByText('accepted-group', { exact: true })).toHaveCount(0)
})

// oxlint-disable-next-line vitest/prefer-each -- Playwright не поддерживает test.each.
for (const status of ['pending', 'conflict'] as const) {
    test(`group сохраняет ${status} recovery и исходный ключ`, async ({ context, page }) => {
        await setSession(context, 'cabinet-own-confirmed')
        await seedRecovery(page, status)
        await page.goto('/en/events/catalog-one/registration?mode=group')
        const labels = getMessages('en').registration
        await expect(
            page.getByRole('button', { name: labels.recoverOperation, exact: true }),
        ).toBeVisible()
        await page.getByRole('button', { name: labels.recoverOperation, exact: true }).click()
        await expect(page.getByRole('textbox', { name: labels.name, exact: true })).toHaveValue(
            'Colleague',
        )
        await expect(page.getByRole('radio', { name: labels.group, exact: true })).toBeChecked()
        const saved = await page.evaluate(() =>
            JSON.parse(sessionStorage.getItem('eventhub-participant-operation')!),
        )
        expect(saved).toMatchObject({ key: operationKey })

        if (status === 'conflict') {
            await page.getByRole('button', { name: labels.startNewRegistration }).click()
            await expect(page.getByRole('radio', { name: labels.group, exact: true })).toBeChecked()
            await expect(page.getByRole('button', { name: labels.add })).toBeEnabled()
        }
    })
}

test('без JavaScript гость переходит по серверной индивидуальной ссылке', async ({ browser }) => {
    const context = await browser.newContext({
        javaScriptEnabled: false,
        baseURL: 'http://localhost:3101',
    })
    const page = await context.newPage()
    await page.goto('/en/events/catalog-one')
    const link = page.getByRole('link', { name: getMessages('en').booking.register, exact: true })
    await expect(link).toBeVisible()
    await expect(link).toHaveAttribute('href', '/en/events/catalog-one/registration')
    await link.click()
    await expect(page).toHaveURL('http://localhost:3101/en/events/catalog-one/registration')
    await context.close()
})

test('истечение последнего места обновляет обе кнопки только после свежей доступности', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-pending')
    await page.clock.install({ time: new Date('2030-01-01T12:00:00Z') })
    let ownReads = 0
    let publicReads = 0
    let release: () => void = () => undefined
    const gate = new Promise<void>((resolve) => {
        release = resolve
    })
    await page.route('**/api/participant/events/*/registration', async (route) => {
        ownReads += 1
        return route.fulfill({
            headers: { Date: 'Tue, 01 Jan 2030 12:00:00 GMT' },
            json: {
                registration:
                    ownReads === 1
                        ? {
                              registrationId: seatId,
                              status: 'pending_payment',
                              holdExpiresAt: '2030-01-01T12:01:00Z',
                          }
                        : null,
            },
        })
    })
    await page.route('**/api/events/*/availability?*', async (route) => {
        publicReads += 1
        const first = publicReads === 1

        if (!first) {
            await gate
        }

        await route.fulfill({
            json: {
                availability: {
                    availableSeats: first ? 0 : 1,
                    canRegister: !first,
                    reason: first ? 'no_seats' : null,
                    calculatedAt: '2030-01-01T12:01:00Z',
                },
                capacity: 1,
                free: false,
            },
        })
    })
    await page.goto('/en/events/catalog-closed')
    const labels = getMessages('en').booking
    await expect(page.getByRole('link', { name: labels.reserved })).toBeVisible()
    await page.clock.pauseAt(new Date((await page.evaluate(() => Date.now())) + 1))
    await page.clock.runFor(60_000)
    await expect.poll(() => ownReads).toBe(2)
    await expect.poll(() => publicReads).toBe(2)
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toHaveCount(0)
    await expect(page.getByRole('link', { name: labels.registerColleagues })).toHaveCount(0)
    release()
    await expect(page.getByRole('link', { name: labels.register, exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: labels.registerColleagues })).toBeVisible()
})

test('недопустимая бронь без срока показывает ошибку вместо собственного места', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-pending')
    await page.route('**/api/participant/events/*/registration', async (route) =>
        route.fulfill({
            json: {
                registration: {
                    registrationId: seatId,
                    status: 'pending_payment',
                    holdExpiresAt: null,
                },
            },
        }),
    )
    await page.goto('/en/events/catalog-one')
    const labels = getMessages('en').booking
    await expect(
        page.getByText(labels.readFailed, { exact: true }).filter({ visible: true }),
    ).toBeVisible()
    await expect(page.getByRole('link', { name: labels.reserved })).toHaveCount(0)
})

test('мобильное собственное место при soldOut имеет одну понятную ссылку в Tab-порядке', async ({
    context,
    page,
}) => {
    await setSession(context, 'cabinet-own-confirmed')
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/en/events/catalog-closed')
    const labels = getMessages('en').booking
    const own = page.getByRole('link', {
        name: `${labels.registered}. ${labels.openOwnBooking}`,
        exact: true,
    })
    await expect(own).toHaveCount(1)
    await expect(own).toBeVisible()
    await own.focus()
    await page.keyboard.press('Tab')
    await expect(own).not.toBeFocused()
    await page.keyboard.press('Shift+Tab')
    await expect(own).toBeFocused()
})

import type { APIResponse } from '@playwright/test'

import { execFileSync } from 'node:child_process'
import { createHash, randomUUID } from 'node:crypto'
import { readFile, writeFile } from 'node:fs/promises'

import { expect as playwrightExpect, test } from '@playwright/test'
import {
    zEmployeeOccupancySummary,
    zErrorResponse,
    zGetSessionResponse,
    zManagementParticipants,
    zRegistrationResponse,
} from '@repo/api/schemas'
import { z } from 'zod'

import { getMessages } from '#/i18n/messages'
import { login } from '#/tests/registration-real/cabinet'
import { docker, previewStand } from '#/tests/registration-real/employee-preview-stand'

const expect = playwrightExpect.configure({ timeout: 20_000 })
const baseURL = process.env.INGRESS_TEST_URL ?? 'http://eventhub.127.0.0.1.nip.io:8090'
const apiURL = process.env.EMPLOYEE_PREVIEW_API_URL ?? 'http://127.0.0.1:8090'
const api = process.env.EMPLOYEE_PREVIEW_API_CONTAINER ?? 'eventhub-doubles-api-1'
const cms = process.env.EMPLOYEE_PREVIEW_CMS_CONTAINER ?? 'eventhub-doubles-bitrix-1'
const database = process.env.EMPLOYEE_PREVIEW_DB_CONTAINER ?? 'eventhub-doubles-postgres-1'

test.use({
    baseURL,
    screenshot: 'off',
    trace: 'off',
    video: 'off',
    launchOptions: {
        args: [
            '--host-resolver-rules=MAP eventhub.127.0.0.1.nip.io 127.0.0.1',
            '--no-proxy-server',
        ],
    },
})

test('одна сессия сотрудника: off → on → off сохраняет участников, warning и CSV', async ({
    context,
    page,
}) => {
    test.setTimeout(600_000)
    const labels = getMessages('en').management
    const stand = previewStand(api)
    const run = `ui54-${randomUUID().slice(0, 8)}`
    const email = `management-${run}@example.test`
    const fixture = z
        .object({
            eventId: z.string().regex(/^\d+$/),
            organizers: z.object({ first: z.string().regex(/^\d+$/) }),
        })
        .parse(
            JSON.parse(
                docker(
                    'exec',
                    cms,
                    'php',
                    '/opt/eventhub/acceptance/management-fixture.php',
                    'create',
                    run,
                ),
            ),
        )
    const { eventId } = fixture
    const participantsPath = `/en/organizer/events/${eventId}/participants`
    const summaryPath = `/en/management/events/${eventId}/occupancy-summary`
    const seats = [
        { name: 'Проверка 5.4; "Анна"\nПетрова', email: `${run}-first@example.test` },
        { name: 'Проверка 5.4 Борис', email: `${run}-second@example.test` },
    ]
    const stages: Record<string, unknown>[] = []
    const privateDocuments: string[] = []
    const browserAuthorization: string[] = []
    page.on('request', (request) => {
        if (request.headers().authorization !== undefined) {
            browserAuthorization.push(new URL(request.url()).pathname)
        }
    })
    let token = ''
    let owner = ''
    let capacityChanged = false

    async function privateDocument(path: string) {
        const response = await page.goto(path, { waitUntil: 'domcontentloaded' })
        expect(response?.headers()['cache-control']).toContain('no-store')
        await expect(page.locator('meta[name=robots]').first()).toHaveAttribute(
            'content',
            /noindex/,
        )
        const html = await page.content()
        expect(html.includes(token)).toBe(false)
        privateDocuments.push(path)
    }

    const apiRequest = async (path: string) =>
        page.request.get(`${apiURL}/api/v1${path}`, {
            headers: { Host: 'api.eventhub.127.0.0.1.nip.io', Authorization: `Bearer ${token}` },
        })
    const setCapacity = (capacity: number) =>
        docker(
            'exec',
            cms,
            'php',
            '-r',
            `require '/opt/eventhub/bootstrap.php'; $b=CIBlock::GetList([], ['XML_ID'=>'eventhub-events'])->Fetch(); CIBlockElement::SetPropertyValuesEx(${eventId}, (int)$b['ID'], ['CAPACITY'=>${capacity}]);`,
        )

    const sameSession = async () => {
        const cookies = await context.cookies()
        const cookie = cookies.find((item) => item.name === 'eventhub-participant-session')
        expect(cookie?.value === token).toBe(true)
        const response = await page.request.get('/api/participant/session')
        expect(response.status()).toBe(200)
        const { user } = zGetSessionResponse.parse(await response.json())
        expect(user.id).toBe(owner)
        expect(user.roles).toEqual(expect.arrayContaining(['ROLE_EMPLOYEE', 'ROLE_ORGANIZER']))
    }

    const numericWarning = async (
        response: Pick<APIResponse, 'headers' | 'json' | 'status'>,
        enabled: boolean,
    ) => {
        expect(response.status()).toBe(200)
        expect(response.headers()['cache-control']).toContain('no-store')
        const body = zManagementParticipants.parse(await response.json())
        expect(body.event.features.occupancySummaryAvailable).toBe(enabled)
        expect(body.event.warning).toEqual({
            code: 'capacity_conflict',
            capacity: 1,
            occupiedSeats: 2,
        })
        expect(body.event.availability.availableSeats).toBe(0)
        expect(body.pagination.totalItems).toBe(2)
        expect(body.items.map((row) => row.participantEmail).sort()).toEqual(
            seats.map((seat) => seat.email).sort(),
        )
        expect(body.items.every((row) => row.status === 'confirmed')).toBe(true)
        return body.items.map((row) => row.registrationId).sort()
    }

    async function checkPreview(enabled: boolean, index: number) {
        const direct = await apiRequest(`/events/${eventId}/occupancy-summary`)
        expect(direct.headers()['cache-control']).toContain('no-store')
        expect(direct.status()).toBe(enabled ? 200 : 404)

        if (enabled) {
            expect(zEmployeeOccupancySummary.parse(await direct.json())).toMatchObject({
                eventId,
                capacity: 1,
                confirmedSeats: 2,
                heldSeats: 0,
                occupiedSeats: 2,
                availableSeats: 0,
                capacityConflict: true,
            })
        } else {
            expect(zErrorResponse.parse(await direct.json()).error.code).toBe(
                'feature_not_available',
            )

            if (index === 2) {
                await expect(
                    page.getByRole('button', { name: labels.summaryRefresh, exact: true }),
                ).toHaveCount(0)
                const initialDocument = await page.evaluate(() => performance.timeOrigin)
                const endpoint = `/api/participant/management-events/${eventId}/occupancy-summary`
                const read = page.waitForResponse(
                    (response) => {
                        const { pathname } = new URL(response.url())
                        return (
                            pathname === endpoint ||
                            (pathname === summaryPath && response.request().headers().rsc === '1')
                        )
                    },
                    { timeout: 30_000 },
                )
                await returnToTab()
                const response = await read
                expect(response.status()).toBe(
                    new URL(response.url()).pathname === endpoint ? 404 : 200,
                )
                await expect(page.getByRole('main').getByRole('alert')).toHaveText(
                    labels.summaryUnavailable,
                )
                await expect(
                    page.getByRole('region', { name: labels.occupancySummary }),
                ).toHaveCount(0)
                await expect(page.getByRole('main').locator('dl')).toHaveCount(0)
                expect(await page.evaluate(() => performance.timeOrigin)).toBe(initialDocument)
            }

            await privateDocument(summaryPath)
            await expect(page.getByRole('main').getByRole('alert')).toHaveText(
                labels.summaryUnavailable,
            )
            await expect(page.getByRole('main').locator('dl')).toHaveCount(0)
        }

        return direct
    }

    async function returnToTab() {
        const protocol = await context.newCDPSession(page)
        // Playwright удерживает фокус вкладки; отключаем эмуляцию для настоящих blur/focus.
        await protocol.send('Emulation.setFocusEmulationEnabled', { enabled: false })
        const { windowId } = await protocol.send('Browser.getWindowForTarget')
        await protocol.send('Browser.setWindowBounds', {
            windowId,
            bounds: { windowState: 'minimized' },
        })
        await protocol.send('Browser.setWindowBounds', {
            windowId,
            bounds: { windowState: 'normal' },
        })
        await protocol.send('Emulation.setFocusEmulationEnabled', { enabled: true })
        await protocol.detach()
    }

    async function downloadCsv() {
        const main = page.getByRole('main')
        await main.getByRole('button', { name: labels.exportOpen, exact: true }).click()
        const dialog = page.getByRole('dialog', { name: labels.exportTitle })
        const [download, csv] = await Promise.all([
            page.waitForEvent('download'),
            page.waitForResponse((response) => response.url().includes(`/participants/export?`)),
            dialog.getByRole('button', { name: labels.exportCsv, exact: true }).click(),
        ])
        expect(csv.status()).toBe(200)
        expect(csv.headers()['content-type']).toContain('text/csv')
        expect(csv.headers()['content-disposition']).toContain('attachment;')
        expect(csv.headers()['cache-control']).toContain('no-store')
        const file = await download.path()

        if (file === null) {
            throw new Error('CSV не передан браузеру')
        }

        const bytes = await readFile(file)
        expect(bytes.equals(await csv.body())).toBe(true)
        expect(bytes.subarray(0, 3).equals(Buffer.from([0xef, 0xbb, 0xbf]))).toBe(false)
        const parsed = z
            .array(z.tuple([z.string(), z.string(), z.string(), z.string()]))
            .parse(
                JSON.parse(
                    execFileSync(
                        'python3',
                        [
                            '-c',
                            'import csv,io,json,sys; print(json.dumps(list(csv.reader(io.StringIO(sys.stdin.buffer.read().decode("utf-8"), newline=""), delimiter=";"))))',
                        ],
                        { input: bytes, encoding: 'utf8' },
                    ),
                ),
            )
        expect(parsed[0]).toEqual(['e-mail', 'имя', 'дата записи', 'статус записи'])
        expect(parsed).toHaveLength(3)
        expect(parsed.every((row) => row.length === 4)).toBe(true)
        expect(
            parsed
                .slice(1)
                .map(([address, name, , status]) => ({ email: address, name, status }))
                .sort((a, b) => a.email.localeCompare(b.email)),
        ).toEqual(seats.map((seat) => ({ ...seat, status: 'confirmed' })))
        expect(
            parsed.slice(1).every((row) => /^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/.test(row[2])),
        ).toBe(true)
        return { bytes, csv, dialog }
    }

    async function runStage(index: number, enabled: boolean, registrationIds: string[]) {
        if (index === 1) {
            await privateDocument(participantsPath)
            await expect(
                page.getByRole('region', { name: labels.participants, exact: true }),
            ).toBeVisible()
            await expect(
                page.getByRole('button', { name: getMessages('en').shell.accountMenu }),
            ).toBeEnabled()
            await expect(
                page.getByRole('link', { name: labels.occupancySummary, exact: true }),
            ).toHaveCount(0)
        }

        if (index > 0) {
            stand.apply(enabled)
        }

        await sameSession()
        const direct = await checkPreview(enabled, index)

        const rows = await numericWarning(
            await apiRequest(`/organizer/events/${eventId}/participants`),
            enabled,
        )
        expect(rows).toEqual(registrationIds)

        if (index !== 1) {
            await privateDocument(participantsPath)
        }

        const main = page.getByRole('main')
        await expect(
            page.getByRole('button', { name: getMessages('en').shell.accountMenu, exact: true }),
        ).toBeEnabled()
        await expect(main.getByRole('button', { name: labels.refreshParticipants })).toHaveCount(0)
        const initialDocument = await page.evaluate(() => performance.timeOrigin)
        const endpoint = `/api/participant/management-events/${eventId}/participants`
        const read = page.waitForResponse(
            (response) => {
                const { pathname } = new URL(response.url())
                return (
                    pathname === endpoint ||
                    (pathname === participantsPath && response.request().headers().rsc === '1')
                )
            },
            { timeout: 30_000 },
        )
        await returnToTab()
        const refreshedResponse = await read
        expect(refreshedResponse.status()).toBe(200)
        const participantsResponse =
            new URL(refreshedResponse.url()).pathname === endpoint
                ? refreshedResponse
                : await apiRequest(`/organizer/events/${eventId}/participants`)
        expect(await numericWarning(participantsResponse, enabled)).toEqual(registrationIds)
        expect(await page.evaluate(() => performance.timeOrigin)).toBe(initialDocument)
        const warning = main.getByRole('alert').filter({ hasText: labels.capacityConflict })
        await expect(warning).toBeVisible()
        await expect(warning).toContainText('2 / 1')
        await expect(warning).toContainText(`${labels.available}: 0`)
        await expect(warning.getByRole('link', { name: labels.openBitrix })).toBeVisible()

        for (const seat of seats) {
            await expect(main.getByText(seat.email, { exact: true })).toBeVisible()
        }

        const link = main.getByRole('link', { name: labels.occupancySummary, exact: true })
        await expect(link).toHaveCount(enabled ? 1 : 0)

        const { bytes, csv, dialog } = await downloadCsv()
        const hash = createHash('sha256').update(bytes).digest('hex')

        if (stages.length > 0) {
            expect(hash).toBe(stages[0]!.csvSha256)
        }

        stages.push({
            enabled,
            hint: enabled,
            directStatus: direct.status(),
            registrationIds: rows,
            warning: { capacity: 1, occupiedSeats: 2, availableSeats: 0 },
            csvStatus: csv.status(),
            csvBytes: bytes.length,
            csvSha256: hash,
        })
        await page.keyboard.press('Escape')
        await expect(dialog).not.toBeVisible()

        await privateDocument('/en/organizer')
        await expect(
            main.getByRole('link', { name: labels.occupancySummary, exact: true }),
        ).toHaveCount(enabled ? 1 : 0)

        if (enabled) {
            await expect(link).toHaveAttribute('href', summaryPath)
            await link.click()
            const summary = page.getByRole('region', { name: labels.occupancySummary })
            await expect(summary).toBeVisible()

            for (const [label, value] of [
                [labels.capacity, 1],
                [labels.summaryConfirmed, 2],
                [labels.summaryHeld, 0],
                [labels.occupiedSeats, 2],
                [labels.available, 0],
            ] as const) {
                await expect(
                    summary
                        .locator('dt')
                        .filter({ hasText: new RegExp(`^${label}$`) })
                        .locator('..')
                        .locator('dd'),
                ).toHaveText(String(value))
            }

            await expect(summary.getByText(eventId, { exact: true })).toBeVisible()

            for (const seat of seats) {
                await expect(summary).not.toContainText(seat.email)
            }

            await privateDocument(summaryPath)
            await expect(page.getByRole('region', { name: labels.occupancySummary })).toBeVisible()
        }
    }

    async function verifyRestoredAccess() {
        if (token.length === 0) {
            return {}
        }

        const restored = await apiRequest(`/events/${eventId}/occupancy-summary`)
        const originalEnabled = ['1', 'true'].includes(stand.originalFlag)
        expect(restored.status()).toBe(originalEnabled ? 200 : 404)
        await sameSession()
        const sessionCount = docker(
            'exec',
            database,
            'psql',
            '-U',
            'eventhub',
            '-d',
            'eventhub',
            '-At',
            '-c',
            `SELECT count(*) FROM identity_session WHERE user_id='${owner}' AND revoked_at IS NULL AND expires_at > now()`,
        )
        expect(sessionCount).toBe('1')
        return { restoredDirectStatus: restored.status(), activeSessions: Number(sessionCount) }
    }

    try {
        stand.apply(false)
        await expect
            .poll(async () => {
                const response = await page.request.get(`${apiURL}/api/v1/en/events/${eventId}`, {
                    headers: { Host: 'api.eventhub.127.0.0.1.nip.io' },
                })
                return response.status()
            })
            .toBe(200)
        await page.goto(participantsPath, { waitUntil: 'domcontentloaded' })
        await expect(page).toHaveURL(
            (url) =>
                url.pathname === '/en/auth' &&
                url.searchParams.get('returnTo') === participantsPath,
        )
        await login(page, participantsPath, email)
        const session = await page.request.get('/api/participant/session')
        expect(session.headers()['cache-control']).toContain('no-store')
        owner = zGetSessionResponse.parse(await session.json()).user.id
        const cookies = await context.cookies()
        token =
            cookies.find((cookie) => cookie.name === 'eventhub-participant-session')?.value ?? ''
        expect(token.length > 0).toBe(true)
        const cookie = cookies.find((item) => item.name === 'eventhub-participant-session')!
        expect(cookie.httpOnly).toBe(true)
        expect(cookie.sameSite).toBe('Lax')
        expect(cookie.path).toBe('/')
        expect(cookie.domain).toBe(new URL(baseURL).hostname)
        expect(cookie.secure).toBe(new URL(baseURL).protocol === 'https:')
        expect(cookie.expires).toBeGreaterThan(Date.now() / 1000)
        expect(
            await page.evaluate(() => document.cookie.includes('eventhub-participant-session')),
        ).toBe(false)
        // Доверенная подготовка только нового аккаунта по схеме identity-demo.sql; сессия остаётся прежней.
        docker(
            'exec',
            database,
            'psql',
            '-U',
            'eventhub',
            '-d',
            'eventhub',
            '-v',
            'ON_ERROR_STOP=1',
            '-c',
            `UPDATE identity_user SET roles='["ROLE_ORGANIZER","ROLE_EMPLOYEE"]', organizer_source_id='${fixture.organizers.first}' WHERE id='${owner}' AND normalized_email='${email}'`,
        )
        await sameSession()
        const created = await page.request.post(`${apiURL}/api/v1/registrations`, {
            headers: {
                Host: 'api.eventhub.127.0.0.1.nip.io',
                Authorization: `Bearer ${token}`,
                'Idempotency-Key': randomUUID(),
            },
            data: { eventId, registrationMode: 'group', participants: seats },
        })
        expect(created.status()).toBe(201)
        const group = zRegistrationResponse.parse(await created.json())
        const registrationIds = group.seats.map((seat) => seat.registrationId).sort()
        capacityChanged = true
        setCapacity(1)
        await expect
            .poll(async () => {
                const response = await apiRequest(`/organizer/events/${eventId}/participants`)

                if (response.status() !== 200) {
                    return response.status()
                }

                const body = zManagementParticipants.parse(await response.json())
                return body.event.warning?.code
            })
            .toBe('capacity_conflict')

        for (const [index, enabled] of [false, true, false].entries()) {
            await runStage(index, enabled, registrationIds)
        }

        await sameSession()
    } finally {
        try {
            if (capacityChanged) {
                setCapacity(10)
                await expect
                    .poll(async () => {
                        const response = await apiRequest(
                            `/organizer/events/${eventId}/participants`,
                        )

                        if (response.status() !== 200) {
                            return response.status()
                        }
                        return zManagementParticipants.parse(await response.json()).event.capacity
                    })
                    .toBe(10)
            }
        } finally {
            const restoration = stand.restore()
            const restoredAccess = await verifyRestoredAccess()
            const evidence = {
                run,
                eventId,
                owner,
                originalFlag: stand.originalFlag,
                stages,
                restoration,
                ...restoredAccess,
            }
            await writeFile(
                test.info().outputPath('employee-preview-evidence.json'),
                `${JSON.stringify(evidence, null, 2)}\n`,
            )
            await test.info().attach('employee-preview-evidence', {
                body: JSON.stringify(evidence, null, 2),
                contentType: 'application/json',
            })
            process.stdout.write(`${JSON.stringify(evidence)}\n`)
        }
    }

    const messages = getMessages('en')
    await privateDocument(participantsPath)
    await page.getByRole('button', { name: messages.shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: messages.auth.signOut }).click()
    await expect
        .poll(async () => {
            const cookies = await context.cookies()
            return cookies.some((cookie) => cookie.name === 'eventhub-participant-session')
        })
        .toBe(false)
    const replay = await page.request.get('/api/participant/session', {
        headers: { Cookie: `eventhub-participant-session=${token}` },
    })
    expect(replay.status()).toBe(401)
    expect(replay.headers()['cache-control']).toContain('no-store')
    await page.goto(participantsPath, { waitUntil: 'domcontentloaded' })
    await expect(page.getByRole('textbox', { name: messages.auth.email })).toBeVisible()
    await expect(page.getByRole('main')).not.toContainText(seats[0]!.email)
    const evidence = {
        baseURL,
        guestReturnTo: participantsPath,
        cookie: {
            httpOnly: true,
            sameSite: 'Lax',
            path: '/',
            secure: new URL(baseURL).protocol === 'https:',
        },
        cookieHiddenFromJavaScript: true,
        privateDocuments,
        browserAuthorization,
        logout: {
            cookieRemoved: true,
            oldCookieStatus: replay.status(),
            directLinkRequiresLogin: true,
        },
    }
    expect(browserAuthorization).toEqual([])
    await writeFile(
        test.info().outputPath('management-privacy-evidence.json'),
        `${JSON.stringify(evidence, null, 2)}\n`,
    )
})

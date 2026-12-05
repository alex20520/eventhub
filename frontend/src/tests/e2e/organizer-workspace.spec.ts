import type { APIResponse, Response } from '@playwright/test'

import { execFileSync } from 'node:child_process'
import { createHash, randomUUID } from 'node:crypto'
import { readFile, writeFile } from 'node:fs/promises'

import { expect as playwrightExpect, test } from '@playwright/test'
import {
    zErrorResponse,
    zGetSessionResponse,
    zManagementParticipants,
    zRegistrationResponse,
} from '@repo/api/schemas'
import { z } from 'zod'

import { getMessages } from '#/i18n/messages'
import { login } from '#/tests/registration-real/cabinet'
import { docker } from '#/tests/registration-real/employee-preview-stand'

const expect = playwrightExpect.configure({ timeout: 20_000 })
const baseURL = process.env.INGRESS_TEST_URL ?? 'http://eventhub.127.0.0.1.nip.io:8090'
const apiURL = process.env.ORGANIZER_TEST_API_URL ?? 'http://127.0.0.1:8090'
const cms = process.env.ORGANIZER_TEST_CMS_CONTAINER ?? 'eventhub-doubles-bitrix-1'
const database = process.env.ORGANIZER_TEST_DB_CONTAINER ?? 'eventhub-doubles-postgres-1'
const fixtureSchema = z.object({
    eventId: z.string().regex(/^\d+$/),
    organizers: z.object({
        first: z.string().regex(/^\d+$/),
        second: z.string().regex(/^\d+$/),
    }),
    assigned: z.string().regex(/^\d+$/),
    sourceVersion: z.number().int(),
})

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

test('фильтрует участников и CSV, теряет доступ в прежней сессии после импорта назначения', async ({
    context,
    page,
}) => {
    test.setTimeout(180_000)
    const labels = getMessages('en').management
    const run = `ui61-${randomUUID().slice(0, 8)}`
    const fixture = (operation: 'create' | 'second') =>
        fixtureSchema.parse(
            JSON.parse(
                docker(
                    'exec',
                    cms,
                    'php',
                    '/opt/eventhub/acceptance/management-fixture.php',
                    operation,
                    run,
                ),
            ),
        )
    const initial = fixture('create')
    const { eventId, organizers } = initial
    const email = `management-${run}-first@example.test`
    const owner = randomUUID()
    const participantsPath = `/en/organizer/events/${eventId}/participants`
    const handler = `/api/participant/management-events/${eventId}/participants`
    const seats = [
        { name: 'Проверка 6.1; "Анна"\nПетрова', email: `${run}-cancelled@example.test` },
        { name: 'Проверка 6.1 Борис', email: `${run}-confirmed@example.test` },
    ]
    const sql = (query: string) =>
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
            '-At',
            '-c',
            query,
        )
    const imported = () =>
        sql(
            `SELECT c.source_version || ':' || c.sync_status || ':' || a.organizer_source_id
         FROM event_content c JOIN organizer_assignment a ON a.event_id=c.source_id
         WHERE c.source_id='${eventId}'`,
        )

    // Доверенная подготовка только нового аккаунта по identity-demo.sql; вход создаёт обычную сессию.
    sql(`INSERT INTO identity_user (id, normalized_email, roles, organizer_source_id)
         VALUES ('${owner}', '${email}', '["ROLE_ORGANIZER"]', '${organizers.first}')`)
    await expect.poll(imported).toBe(`${initial.sourceVersion}:synced:${organizers.first}`)
    await login(page, '/en/organizer', email)
    const cookies = await context.cookies()
    const token =
        cookies.find((cookie) => cookie.name === 'eventhub-participant-session')?.value ?? ''
    expect(token.length > 0).toBe(true)
    const auth = { Host: 'api.eventhub.127.0.0.1.nip.io', Authorization: `Bearer ${token}` }
    const apiGet = async (suffix: string) =>
        page.request.get(`${apiURL}/api/v1/organizer/events/${eventId}/${suffix}`, {
            headers: auth,
        })

    async function sameSession() {
        const currentCookies = await context.cookies()
        const cookie = currentCookies.find((item) => item.name === 'eventhub-participant-session')
        expect(cookie?.value === token).toBe(true)
        const response = await page.request.get('/api/participant/session')
        expect(response.status()).toBe(200)
        expect(zGetSessionResponse.parse(await response.json()).user).toMatchObject({
            id: owner,
            roles: expect.arrayContaining(['ROLE_ORGANIZER']),
        })
        expect(
            sql(`SELECT count(*) FROM identity_session WHERE user_id='${owner}'
            AND revoked_at IS NULL AND expires_at > now()`),
        ).toBe('1')
    }

    await sameSession()
    const created = await page.request.post(`${apiURL}/api/v1/registrations`, {
        headers: { ...auth, 'Idempotency-Key': randomUUID() },
        data: { eventId, registrationMode: 'group', participants: seats },
    })
    expect(created.status()).toBe(201)
    const group = zRegistrationResponse.parse(await created.json())
    expect(group.seats).toHaveLength(2)
    const cancelledId = group.seats.find(
        (seat) => seat.participantName === seats[0]!.name,
    )!.registrationId
    const cancellation = await page.request.post(
        `${apiURL}/api/v1/registrations/${cancelledId}/cancellation`,
        { headers: { ...auth, 'Idempotency-Key': randomUUID() } },
    )
    expect(cancellation.status()).toBe(200)

    const eventLink = page.getByRole('main').getByRole('link', {
        name: new RegExp(`^${labels.participants}: `),
    })
    await expect(eventLink).toHaveCount(1)
    await expect(eventLink).toHaveAttribute('href', participantsPath)
    await eventLink.click()
    await expect(page).toHaveURL(participantsPath)
    const main = page.getByRole('main')
    await expect(main.getByText(seats[1]!.email, { exact: true })).toBeVisible()
    await expect(main.getByText(seats[0]!.email, { exact: true })).toHaveCount(0)
    const filter = main.getByRole('combobox', { name: labels.statusLabel })
    const allRead = page.waitForResponse(
        (response) =>
            response.url().includes(`${handler}?`) &&
            new URL(response.url()).searchParams.get('status') === 'all',
    )
    await filter.click()
    await page.getByRole('option', { name: labels.all, exact: true }).click()
    const allResponse = await allRead
    expect(zManagementParticipants.parse(await allResponse.json()).pagination.totalItems).toBe(2)
    const filteredRead = page.waitForResponse(
        (response) =>
            response.url().includes(`${handler}?`) &&
            new URL(response.url()).searchParams.get('status') === 'cancelled',
    )
    await page.getByRole('option', { name: labels.statuses.cancelled, exact: true }).click()
    await page.keyboard.press('Escape')
    await expect(page).toHaveURL(`${participantsPath}?status=cancelled`)
    const filteredResponse = await filteredRead
    const filtered = zManagementParticipants.parse(await filteredResponse.json())
    expect(filtered.pagination.totalItems).toBe(1)
    expect(filtered.items.map((row) => row.registrationId)).toEqual([cancelledId])
    expect(filtered.items[0]!.status).toBe('cancelled')
    await expect(main.getByText(seats[0]!.email, { exact: true })).toBeVisible()
    await expect(main.getByText(seats[1]!.email, { exact: true })).toHaveCount(0)

    await main.getByRole('button', { name: labels.exportOpen, exact: true }).click()
    const dialog = page.getByRole('dialog', { name: labels.exportTitle })
    const [download, csv] = await Promise.all([
        page.waitForEvent('download'),
        page.waitForResponse((response) => response.url().includes(`${handler}/export?`)),
        dialog.getByRole('button', { name: labels.exportCsv, exact: true }).click(),
    ])
    const search = new URL(csv.url()).searchParams
    expect(search.get('status')).toBe('cancelled')
    expect(search.has('page') || search.has('page_size')).toBe(false)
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
        .array(z.array(z.string()))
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
    const dateParts = new Intl.DateTimeFormat('ru-RU', {
        timeZone: filtered.event.timezone,
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(filtered.items[0]!.createdAt))
    const part = (type: Intl.DateTimeFormatPartTypes) =>
        dateParts.find((p) => p.type === type)!.value
    expect(parsed).toEqual([
        ['e-mail', 'имя', 'дата записи', 'статус записи'],
        [
            seats[0]!.email,
            seats[0]!.name,
            `${part('day')}.${part('month')}.${part('year')} ${part('hour')}:${part('minute')}`,
            'cancelled',
        ],
    ])
    await expect(dialog.getByRole('status')).toHaveText(labels.exportDone)
    const audit =
        sql(`SELECT id || ':' || state || ':' || statuses || ':' || row_count || ':' || byte_count
        FROM export_audit WHERE event_id='${eventId}' AND actor_id='${owner}'`)
    const exportId = z.uuid().parse(download.suggestedFilename().slice(13, -4))
    expect(audit).toBe(`${exportId}:generated:cancelled:1:${bytes.length}`)

    // Оставляем диалог открытым: следующий явный экспорт обязан перепроверить назначение.
    const transferred = fixture('second')
    expect(transferred.assigned).toBe(organizers.second)
    expect(transferred.sourceVersion).toBeGreaterThan(initial.sourceVersion)
    await expect.poll(imported).toBe(`${transferred.sourceVersion}:synced:${organizers.second}`)
    await sameSession()
    const denied: Record<string, unknown>[] = []

    function forbiddenHeaders(response: APIResponse | Response) {
        expect(response.status()).toBe(403)
        expect(response.headers()['cache-control']).toContain('no-store')
        expect(response.headers()['content-type']).toContain('application/json')
        expect(response.headers()['content-disposition']).toBeUndefined()
    }

    async function forbidden(response: APIResponse, operation: string) {
        forbiddenHeaders(response)
        const body: unknown = await response.json()
        expect(Object.keys(z.record(z.string(), z.unknown()).parse(body))).toEqual(['error'])
        const { error } = operation.startsWith('bff-')
            ? z
                  .object({ error: zErrorResponse.shape.error.pick({ code: true }).strict() })
                  .strict()
                  .parse(body)
            : zErrorResponse.parse(body)
        expect(error.code).toBe('forbidden')
        const text = JSON.stringify(body)

        for (const seat of seats) {
            expect(text.includes(seat.email) || text.includes(seat.name)).toBe(false)
        }

        denied.push({
            operation,
            status: response.status(),
            code: error.code,
            requestId: 'requestId' in error ? error.requestId : undefined,
        })
    }

    const unexpectedDownloads: string[] = []
    page.on('download', (item) => unexpectedDownloads.push(item.suggestedFilename()))
    const exportDenied = page.waitForResponse((response) =>
        response.url().includes(`${handler}/export?`),
    )
    await dialog.getByRole('button', { name: labels.exportCsv, exact: true }).click()
    // При 403 компонент размонтируется и прерывает fetch; тело проверяем отдельным GET той же сессии.
    forbiddenHeaders(await exportDenied)
    denied.push({ operation: 'ui-export', status: 403 })
    await expect(main.getByRole('alert')).toHaveText(labels.forbidden)
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(main.getByRole('button', { name: labels.exportOpen })).toHaveCount(0)
    await expect(main.getByRole('table')).toHaveCount(0)
    const listDenied = page.waitForResponse((response) => response.url().includes(`${handler}?`))
    await main.getByRole('button', { name: labels.refreshParticipants }).click()
    forbiddenHeaders(await listDenied)
    denied.push({ operation: 'ui-list-refresh', status: 403 })

    for (const seat of seats) {
        await expect(main.getByText(seat.email, { exact: true })).toHaveCount(0)
    }

    const handlerAuth = { 'x-participant-owner-id': owner }
    await forbidden(
        await page.request.get(`${handler}?scope=organizer&locale=en&page=1&status=cancelled`, {
            headers: handlerAuth,
        }),
        'bff-list',
    )
    await forbidden(
        await page.request.get(`${handler}/export?scope=organizer&status=cancelled`, {
            headers: handlerAuth,
        }),
        'bff-export',
    )
    await forbidden(await apiGet('participants?status=cancelled'), 'api-list')
    await forbidden(await apiGet('participants/export?status=cancelled'), 'api-export')
    await page.goto(`${participantsPath}?status=cancelled`, { waitUntil: 'domcontentloaded' })
    await expect(main.getByRole('alert')).toHaveText(labels.forbidden)
    await expect(main.getByRole('table')).toHaveCount(0)
    await expect(main.getByRole('button', { name: labels.exportOpen })).toHaveCount(0)
    await page.goto('/en/organizer', { waitUntil: 'domcontentloaded' })
    await expect(eventLink).toHaveCount(0)
    await sameSession()
    expect(unexpectedDownloads).toEqual([])
    expect(sql(`SELECT count(*) FROM export_audit WHERE event_id='${eventId}'`)).toBe('1')
    await writeFile(test.info().outputPath('participants.csv'), bytes)
    const evidence = {
        run,
        eventId,
        owner,
        organizers,
        initialSourceVersion: initial.sourceVersion,
        transferredSourceVersion: transferred.sourceVersion,
        imported: imported(),
        registrationIds: group.seats.map((seat) => seat.registrationId),
        filter: 'cancelled',
        totalRows: 2,
        filteredRows: 1,
        csv: {
            exportId,
            bytes: bytes.length,
            sha256: createHash('sha256').update(bytes).digest('hex'),
            rows: parsed.length - 1,
            timezone: filtered.event.timezone,
        },
        denied,
        sameSession: true,
        activeSessions: 1,
        deniedDownloads: unexpectedDownloads.length,
        exportAuditRows: 1,
    }
    await writeFile(
        test.info().outputPath('evidence.json'),
        `${JSON.stringify(evidence, null, 2)}\n`,
    )
    process.stdout.write(`${JSON.stringify(evidence)}\n`)
})

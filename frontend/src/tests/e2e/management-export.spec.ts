import { execFileSync } from 'node:child_process'
import { readFile } from 'node:fs/promises'

import { expect, test } from '@playwright/test'
import { z } from 'zod'

const baseURL = process.env.INGRESS_TEST_URL ?? 'http://eventhub.127.0.0.1.nip.io:8090'
const api = process.env.EXPORT_TEST_API_CONTAINER ?? 'eventhub-doubles-api-1'
const web = process.env.EXPORT_TEST_WEB_CONTAINER ?? 'eventhub-doubles-frontend-1'

test.use({
    baseURL,
    launchOptions: {
        args: [
            '--host-resolver-rules=MAP eventhub.127.0.0.1.nip.io 127.0.0.1',
            '--no-proxy-server',
        ],
    },
})
test('скачивает 15 000 участников через ingress и сверяет файл с аудитом', async ({
    context,
    page,
}) => {
    test.setTimeout(120_000)
    const event = `csv-browser-${crypto.randomUUID()}`
    const fixture = (operation: string) =>
        execFileSync(
            'docker',
            ['exec', api, 'php', 'tests/Management/export-fixture.php', operation, event],
            { encoding: 'utf8' },
        )
    const { actor, token } = z
        .object({ actor: z.uuid(), token: z.string() })
        .parse(JSON.parse(fixture('seed')))

    try {
        await context.addCookies([
            { name: 'eventhub-participant-session', value: token, url: baseURL, httpOnly: true },
        ])
        await page.goto(`/ru/admin/events/${event}/participants?page=2`, {
            waitUntil: 'networkidle',
        })
        const trigger = page.getByRole('button', { name: 'Выгрузить CSV' })
        await expect(trigger).toBeVisible({ timeout: 60_000 })
        await trigger.click()
        const dialog = page.getByRole('dialog', { name: 'Выгрузка участников' })
        const button = dialog.getByRole('button', { name: 'Скачать CSV' })
        await expect(button).toBeVisible({ timeout: 60_000 })
        const started = Date.now()
        const [download, response] = await Promise.all([
            page.waitForEvent('download'),
            page.waitForResponse((r) => r.url().includes('/participants/export?')),
            button.click(),
        ])
        const elapsedMs = Date.now() - started
        const audit = z
            .array(
                z.object({
                    id: z.uuid(),
                    actor_id: z.uuid(),
                    state: z.string(),
                    row_count: z.coerce.number(),
                    byte_count: z.coerce.number(),
                }),
            )
            .length(1)
            .parse(JSON.parse(fixture('audit')))
        expect(audit).toHaveLength(1)
        const row = audit[0]!
        expect(row.actor_id).toBe(actor)
        expect(row.state).toBe('generated')
        expect(row.row_count).toBe(15_000)
        expect(download.suggestedFilename()).toBe(`participants-${row.id}.csv`)
        const file = await download.path()

        if (!file) {
            throw new Error('Файл недоступен')
        }

        const bytes = await readFile(file)
        expect(bytes.equals(await response.body())).toBe(true)
        expect(bytes.length).toBe(row.byte_count)
        execFileSync('python3', [
            '-c',
            [
                'import csv, sys',
                'with open(sys.argv[1], encoding="utf-8", newline="") as f:',
                ' rows = csv.reader(f, delimiter=";")',
                ' assert next(rows) == ["e-mail","имя","дата записи","статус записи"]',
                ' expected = {str(n)+"@example.test" for n in range(1,15001)}',
                ' for email,name,date,status in rows:',
                '  expected.remove(email)',
                String.raw`  assert (name,date,status) == ('Анна; "А"\nПетрова',"02.01.2026 09:00","confirmed")`,
                ' assert not expected',
            ].join('\n'),
            file,
        ])
        const memory = execFileSync(
            'docker',
            ['stats', '--no-stream', '--format', '{{.MemUsage}}', web],
            { encoding: 'utf8' },
        ).trim()
        const processes = execFileSync('docker', ['top', web, '-eo', 'pid,comm,rss'], {
            encoding: 'utf8',
        }).trim()
        const metrics = JSON.stringify({
            bytes: bytes.length,
            elapsedMs,
            webContainerMemory: memory,
            processes,
        })
        await test
            .info()
            .attach('export-metrics', { body: metrics, contentType: 'application/json' })
        process.stdout.write(`${metrics}\n`)

        const startedRequest = Promise.withResolvers<string>()
        const resume = Promise.withResolvers<undefined>()
        await page.route(
            '**/participants/export?*',
            async (route) => {
                startedRequest.resolve(route.request().url())
                await resume.promise
                await route.continue()
            },
            { times: 1 },
        )
        const nextDownload = page.waitForEvent('download')
        await button.click()
        await page.keyboard.press('Escape')
        await expect(dialog).not.toBeVisible()

        try {
            expect(new URL(await startedRequest.promise).searchParams.get('status')).toBe(
                'confirmed',
            )
            await page.getByRole('combobox', { name: 'Статус записи' }).click()
            await page.getByRole('option', { name: 'Все статусы', exact: true }).click()
            await page.keyboard.press('Escape')
            await expect(page).toHaveURL(/status=all/)
        } finally {
            resume.resolve(undefined)
        }

        const second = await nextDownload
        expect(second.suggestedFilename()).not.toBe(download.suggestedFilename())
        expect(JSON.parse(fixture('audit'))).toHaveLength(2)
    } finally {
        fixture('clean')
    }
})

import type { Response } from '@playwright/test'

import { randomUUID } from 'node:crypto'
import { writeFile } from 'node:fs/promises'

import { expect as playwrightExpect, test } from '@playwright/test'
import {
    zCancellationPayment,
    zCancelRegistrationResponse,
    zGetSessionResponse,
    zManagementParticipants,
    zRegistrationHistoryPage,
} from '@repo/api/schemas'
import { z } from 'zod'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { getHistoryMessages } from '#/modules/management/history-messages'
import { fillGroup, groupReader, login } from '#/tests/registration-real/cabinet'
import { docker } from '#/tests/registration-real/employee-preview-stand'

const expect = playwrightExpect.configure({ timeout: 20_000 })
const baseURL = process.env.INGRESS_TEST_URL ?? 'http://eventhub.127.0.0.1.nip.io:8090'
const cms = process.env.ADMIN_TEST_CMS_CONTAINER ?? 'eventhub-doubles-bitrix-1'
const database = process.env.ADMIN_TEST_DB_CONTAINER ?? 'eventhub-doubles-postgres-1'
const gatewayURL = process.env.ADMIN_TEST_GATEWAY_URL ?? 'http://127.0.0.1:8091'
// reviewStatus общего платежа меняется при возврате доли соседнего места.
const paymentFacts = zCancellationPayment.omit({ reviewStatus: true })

test.use({
    baseURL,
    actionTimeout: 20_000,
    navigationTimeout: 30_000,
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

async function cancellationResult(response: Response) {
    expect(response.status()).toBe(200)
    expect(response.headers()['content-type']).toContain('text/x-component')
    const accepted = z.object({
        kind: z.literal('accepted'),
        status: z.literal(200),
        data: zCancelRegistrationResponse,
    })

    const stream = await response.text()

    // Server Action возвращает данные команды в Flight; сырой поток в отчёт не сохраняем.
    for (const line of stream.split('\n')) {
        const json = line.slice(line.indexOf(':') + 1)

        if (!json.startsWith('{')) {
            continue
        }

        const result = accepted.safeParse(JSON.parse(json))

        if (result.success) {
            return result.data.data
        }
    }

    throw new Error('В ответе Server Action нет принятого результата отмены')
}

test('администратор отменяет одно оплаченное место через D04, сохраняя остальные места группы', async ({
    browser,
    context,
    page,
}) => {
    test.setTimeout(240_000)
    const labels = getMessages('en')
    const text = getHistoryMessages('en')
    const run = `ui62-${randomUUID().slice(0, 8)}`
    const adminId = randomUUID()
    const adminEmail = `${run}-admin@example.test`
    const payerEmail = `${run}-payer@example.test`
    const memberEmail = `${run}-member@example.test`
    const colleagueEmail = `${run}-colleague@example.test`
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
    const fixture = z
        .object({ elementId: z.number().int().positive(), priceMinor: z.literal(150_000) })
        .parse(
            JSON.parse(
                docker(
                    'exec',
                    cms,
                    'php',
                    '/opt/eventhub/acceptance/group-payment-event.php',
                    'create',
                    run,
                ),
            ),
        )
    const eventId = String(fixture.elementId)
    await expect
        .poll(() => sql(`SELECT sync_status FROM event_content WHERE source_id='${eventId}'`))
        .toBe('synced')
    // Только новый администратор получает роль по identity-demo.sql; сессии создаёт обычный вход.
    sql(
        `INSERT INTO identity_user (id, normalized_email, roles) VALUES ('${adminId}', '${adminEmail}', '["ROLE_ADMIN"]')`,
    )

    const payerContext = await browser.newContext({ baseURL })
    const chaosResponse = await page.request.get(`${gatewayURL}/_admin/chaos`)
    expect(chaosResponse.status()).toBe(200)
    const originalChaos = z.record(z.string(), z.number()).parse(await chaosResponse.json())

    try {
        const configured = await page.request.put(`${gatewayURL}/_admin/chaos`, {
            data: {
                ...originalChaos,
                error_rate: 0,
                timeout_rate: 0,
                webhook_delay_max_seconds: 1,
                webhook_late_rate: 0,
                webhook_duplicate_rate: 0,
            },
        })
        expect(configured.status()).toBe(200)
        const payerPage = await payerContext.newPage()
        await login(payerPage, `/en/events/${eventId}/registration`, payerEmail)
        await fillGroup(payerPage, payerEmail, memberEmail)
        const form = payerPage.getByRole('form', { name: labels.registration.title })
        await form.getByRole('button', { name: labels.registration.add }).click()
        await form
            .getByRole('textbox', { name: labels.registration.name, exact: true })
            .nth(2)
            .fill('Remaining colleague')
        await form
            .getByRole('textbox', { name: labels.registration.email, exact: true })
            .nth(2)
            .fill(colleagueEmail)
        await form.getByRole('button', { name: new RegExp(labels.registration.payAction) }).click()
        await expect(payerPage).toHaveURL(/\/event-registrations\/[^/]+\/checkout$/)
        const groupId = new URL(payerPage.url()).pathname.split('/').at(-2)!
        const group = await groupReader(payerPage, groupId)
        const initial = await group()
        expect(initial.seats).toHaveLength(3)
        expect(initial.amountMinor).toBe(450_000)
        expect(initial.holdExpiresAt).not.toBeNull()
        await payerPage.getByRole('button', { name: new RegExp(labels.cabinet.list.pay) }).click()
        await payerPage.getByRole('button', { name: 'Оплатить', exact: true }).click()
        await expect(payerPage).toHaveURL(
            (url) => url.pathname === `/en/cabinet/event-registrations/${initial.groupId}`,
        )
        await expect
            .poll(
                async () => {
                    const current = await group()
                    return current.seats.map((seat) => seat.status)
                },
                { timeout: 90_000 },
            )
            .toEqual(['confirmed', 'confirmed', 'confirmed'])
        const paid = await group()
        const cancelled = paid.seats.find((seat) => seat.participant.email === memberEmail)!
        const remaining = paid.seats.filter(
            (seat) => seat.registrationId !== cancelled.registrationId,
        )
        const payment = cancelled.payment!.find(
            (item) => item.status === 'succeeded' && item.accountedAt !== null,
        )!
        expect(payment).toBeDefined()
        expect(remaining).toHaveLength(2)
        expect(paid.holdExpiresAt).toBe(initial.holdExpiresAt)

        for (const seat of paid.seats) {
            expect(seat.holdExpiresAt).toBe(initial.holdExpiresAt)
            expect(seat.payment).toEqual([payment])
        }

        await login(page, '/en/admin', adminEmail)
        const sessionResponse = await page.request.get('/api/participant/session')
        expect(sessionResponse.status()).toBe(200)
        const { user } = zGetSessionResponse.parse(await sessionResponse.json())
        expect(user.id).toBe(adminId)
        expect(user.roles).toContain('ROLE_ADMIN')
        const payerSessionResponse = await payerPage.request.get('/api/participant/session')
        const payerSession = zGetSessionResponse.parse(await payerSessionResponse.json())
        expect(user.id).not.toBe(payerSession.user.id)
        const cookies = await context.cookies()
        const cookie = cookies.find((item) => item.name === 'eventhub-participant-session')
        expect(cookie?.httpOnly).toBe(true)
        const main = page.getByRole('main')
        const participantsPath = `/en/admin/events/${eventId}/participants`
        const eventLink = main.getByRole('link', {
            name: `${labels.management.participants}: ${paid.event.title}`,
            exact: true,
        })
        let eventPages = 1
        await expect(main.getByRole('table', { name: labels.management.admin })).toBeVisible()

        while ((await eventLink.count()) === 0) {
            await main.getByRole('link', { name: labels.management.next, exact: true }).click()
            eventPages += 1
            await expect(page).toHaveURL(`/en/admin?page=${eventPages}`)
            await expect(main.getByRole('table', { name: labels.management.admin })).toBeVisible()
        }

        await eventLink.click()
        await expect(page).toHaveURL(participantsPath)
        const listHandler = `/api/participant/management-events/${eventId}/participants`
        const historyHandler = `/api/participant/management-registrations/${cancelled.registrationId}/history`
        const headers = { 'x-participant-owner-id': adminId }

        const history = async () => {
            const response = await page.request.get(`${historyHandler}?locale=en&page=1`, {
                headers,
            })
            expect(response.status()).toBe(200)
            expect(response.headers()['cache-control']).toContain('no-store')
            return zRegistrationHistoryPage.parse(await response.json())
        }

        const list = async (status: string) => {
            const response = await page.request.get(
                `${listHandler}?scope=admin&locale=en&page=1&status=${status}`,
                { headers },
            )
            expect(response.status()).toBe(200)
            return zManagementParticipants.parse(await response.json())
        }

        const beforeList = await list('confirmed')
        expect(beforeList.pagination.totalItems).toBe(3)
        expect(beforeList.event.occupiedSeats).toBe(3)
        const row = main.getByRole('row').filter({ hasText: memberEmail })
        await expect(row).toBeVisible()
        await row.getByRole('link', { name: cancelled.registrationId, exact: true }).click()
        await expect(page).toHaveURL(`/en/admin/registrations/${cancelled.registrationId}`)
        await expect(main.getByRole('heading', { name: text.history, exact: true })).toBeVisible()
        const beforeHistory = await history()
        expect(beforeHistory.registration.isGroupAuthor).toBe(false)
        expect(beforeHistory.registration.actions.cancel).toMatchObject({
            allowed: true,
            financialConsequence: { status: 'full_refund', amountMinor: 150_000, currency: 'RUB' },
        })
        expect(beforeHistory.timeline).toContainEqual(
            expect.objectContaining({
                kind: 'registration',
                fromStatus: null,
                actorId: payerSession.user.id,
            }),
        )
        expect(beforeHistory.timeline).toContainEqual(
            expect.objectContaining({ kind: 'payment', toStatus: 'succeeded', actorId: null }),
        )
        await expect(main).toContainText(`${text.actor}: ${payerSession.user.id}`)
        await expect(main).toContainText(text.capture)
        await expect(main).toContainText(text.received)

        const previewRead = page.waitForResponse((response) =>
            response.url().includes(`${historyHandler}?`),
        )
        await main
            .getByRole('button', { name: labels.cabinet.cancellationPreview.open, exact: true })
            .click()
        const previewResponse = await previewRead
        expect(previewResponse.status()).toBe(200)
        const preview = zRegistrationHistoryPage.parse(await previewResponse.json())
        expect(preview.registration.actions.cancel).toEqual(
            beforeHistory.registration.actions.cancel,
        )
        const dialog = page.getByRole('dialog', {
            name: labels.cabinet.cancellationPreview.adminTitle,
        })
        await expect(dialog).toContainText(cancelled.registrationId)
        await expect(dialog).toContainText(eventPrice(cancelled, 'en'))
        await expect(dialog).toContainText(labels.cabinet.cancellationPreview.payer)
        const actionRequests: string[] = []
        page.on('request', (request) => {
            if (request.method() === 'POST' && request.headers()['next-action'] !== undefined) {
                actionRequests.push(new URL(request.url()).pathname)
            }
        })
        const commandResponse = page.waitForResponse(
            (response) => response.request().headers()['next-action'] !== undefined,
        )
        await dialog
            .getByRole('button', { name: labels.cabinet.cancellationPreview.confirm, exact: true })
            .click()
        const result = await cancellationResult(await commandResponse)
        expect(result.cancellation).toMatchObject({
            registrationId: cancelled.registrationId,
            groupId: initial.groupId,
            actorId: adminId,
            status: 'cancelled',
            refundWindow: 'at_or_before_24h',
        })
        expect(result.financial.payments.map((item) => paymentFacts.parse(item))).toEqual([
            paymentFacts.parse(payment),
        ])
        expect(['refund_pending', 'refunded']).toContain(result.financial.status)
        expect(result.refunds).toHaveLength(1)
        expect(result.refunds[0]).toMatchObject({
            paymentId: payment.paymentId,
            reason: 'cancelled_share',
            amountMinor: 150_000,
            currency: 'RUB',
        })
        await expect(dialog).toHaveCount(0)
        await expect(
            main.getByRole('status').filter({ hasText: labels.status.states.bookingCancelled }),
        ).toBeVisible()
        await expect(main.getByRole('region', { name: text.money })).toContainText(
            labels.cabinet.cancellationResult.outcomes.refunded,
            { timeout: 90_000 },
        )
        const finalHistory = await history()
        expect(finalHistory.registration.financial?.status).toBe('refunded')
        expect(finalHistory.registration.cancellation).toEqual(result.cancellation)
        expect(finalHistory.registration.refund).toEqual([
            { ...result.refunds[0], status: 'succeeded' },
        ])
        const cancelledFact = finalHistory.timeline.filter(
            (fact) => fact.kind === 'registration' && fact.toStatus === 'cancelled',
        )
        expect(cancelledFact).toHaveLength(1)
        expect(cancelledFact[0]).toMatchObject({
            actorId: adminId,
            fromStatus: 'confirmed',
            operationId: result.cancellation.cancellationId,
            reason: 'at_or_before_24h',
        })
        expect(finalHistory.timeline).toContainEqual(
            expect.objectContaining({
                kind: 'refund',
                toStatus: 'succeeded',
                actorId: null,
                amountMinor: '150000',
            }),
        )
        await expect(main).toContainText(`${text.actor}: ${adminId}`)
        await expect(main).toContainText(result.cancellation.cancellationId)

        await main
            .getByRole('navigation', { name: labels.event.breadcrumb })
            .getByRole('link', { name: labels.management.participants, exact: true })
            .click()
        await expect(page).toHaveURL(participantsPath)
        await expect(main.getByRole('row').filter({ hasText: memberEmail })).toHaveCount(0)

        for (const seat of remaining) {
            await expect(
                main.getByRole('row').filter({ hasText: seat.participant.email }),
            ).toBeVisible()
        }

        const afterList = await list('confirmed')
        expect(afterList.pagination.totalItems).toBe(2)
        expect(afterList.event.occupiedSeats).toBe(2)
        expect(afterList.event.availability.availableSeats).toBe(8)
        await expect(
            main
                .locator('dl > div')
                .filter({ hasText: labels.management.matchingParticipants })
                .locator('dd'),
        ).toHaveText('2')
        await expect(
            main
                .locator('dl > div')
                .filter({ hasText: labels.management.occupiedSeats })
                .locator('dd'),
        ).toHaveText('2')
        const filter = main.getByRole('combobox', { name: labels.management.statusLabel })
        const allResponse = page.waitForResponse(
            (response) =>
                response.url().includes(`${listHandler}?`) &&
                new URL(response.url()).searchParams.get('status') === 'all',
        )
        await filter.click()
        await page.getByRole('option', { name: labels.management.all, exact: true }).click()
        const allRead = await allResponse
        const all = zManagementParticipants.parse(await allRead.json())
        expect(all.pagination.totalItems).toBe(3)
        const filteredResponse = page.waitForResponse(
            (response) =>
                response.url().includes(`${listHandler}?`) &&
                new URL(response.url()).searchParams.get('status') === 'cancelled',
        )
        await page
            .getByRole('option', { name: labels.management.statuses.cancelled, exact: true })
            .click()
        await page.keyboard.press('Escape')
        await expect(page).toHaveURL(`${participantsPath}?status=cancelled`)
        const filteredRead = await filteredResponse
        const filtered = zManagementParticipants.parse(await filteredRead.json())
        expect(filtered.pagination.totalItems).toBe(1)
        expect(filtered.items.map((seat) => seat.registrationId)).toEqual([
            cancelled.registrationId,
        ])
        await expect(main.getByRole('row').filter({ hasText: memberEmail })).toContainText(
            labels.cabinet.cancellationResult.outcomes.refunded,
        )
        const finalGroup = await group()
        expect(finalGroup.seats).toHaveLength(3)
        expect(finalGroup.holdExpiresAt).toBe(initial.holdExpiresAt)
        expect(finalGroup.amountMinor).toBe(300_000)

        for (const seat of remaining) {
            const current = finalGroup.seats.find(
                (item) => item.registrationId === seat.registrationId,
            )
            expect(current).toMatchObject({
                registrationId: seat.registrationId,
                participant: seat.participant,
                status: 'confirmed',
                holdExpiresAt: initial.holdExpiresAt,
                amountMinor: seat.amountMinor,
                currency: seat.currency,
                cancellation: null,
                financial: null,
                refund: null,
            })
            expect(current?.payment?.map((item) => paymentFacts.parse(item))).toEqual([
                paymentFacts.parse(payment),
            ])
            expect(current?.actions.cancel).toEqual(seat.actions.cancel)
            expect(current?.actions.pay).toMatchObject({
                allowed: false,
                amountMinor: 300_000,
                holdExpiresAt: initial.holdExpiresAt,
            })
            expect(
                afterList.items.find((item) => item.registrationId === seat.registrationId),
            ).toMatchObject({
                status: 'confirmed',
                holdExpiresAt: initial.holdExpiresAt,
                amountMinor: 150_000,
                refund: [],
            })
        }

        expect(
            finalGroup.seats.find((seat) => seat.registrationId === cancelled.registrationId)
                ?.refund,
        ).toEqual(finalHistory.registration.refund)
        expect(actionRequests).toEqual([`/en/admin/registrations/${cancelled.registrationId}`])
        const finalCookies = await context.cookies()
        expect(
            finalCookies.find((item) => item.name === cookie?.name)?.value === cookie?.value,
        ).toBe(true)
        expect(
            sql(
                `SELECT count(*) FROM registration_cancellation c JOIN registration r ON r.id=c.registration_id WHERE r.group_id='${initial.groupId}'`,
            ),
        ).toBe('1')
        const evidence = {
            run,
            eventId,
            groupId: initial.groupId,
            adminId,
            payerId: payerSession.user.id,
            eventPages,
            cancelledRegistrationId: cancelled.registrationId,
            paymentId: payment.paymentId,
            initialAmountMinor: initial.amountMinor,
            holdExpiresAt: initial.holdExpiresAt,
            cancellation: result.cancellation,
            commandFinancialStatus: result.financial.status,
            finalFinancialStatus: finalHistory.registration.financial?.status,
            refunds: finalHistory.registration.refund,
            cancellationFact: cancelledFact[0],
            remaining: remaining.map((seat) => ({
                registrationId: seat.registrationId,
                status: seat.status,
                holdExpiresAt: seat.holdExpiresAt,
                amountMinor: seat.amountMinor,
                unchanged: true,
            })),
            filteredTotals: {
                confirmedBefore: beforeList.pagination.totalItems,
                confirmedAfter: afterList.pagination.totalItems,
                cancelled: filtered.pagination.totalItems,
            },
            occupiedBefore: beforeList.event.occupiedSeats,
            occupiedAfter: afterList.event.occupiedSeats,
            availableAfter: afterList.event.availability.availableSeats,
            commandCount: actionRequests.length,
            sameAdminSession: true,
        }
        await writeFile(
            test.info().outputPath('evidence.json'),
            `${JSON.stringify(evidence, null, 2)}\n`,
        )
        process.stdout.write(`${JSON.stringify(evidence)}\n`)
    } finally {
        await payerContext.close()
        const restored = await page.request.put(`${gatewayURL}/_admin/chaos`, {
            data: originalChaos,
        })
        expect(restored.status()).toBe(200)
        const currentChaos = await page.request.get(`${gatewayURL}/_admin/chaos`)
        expect(await currentChaos.json()).toEqual(originalChaos)
        await writeFile(
            test.info().outputPath('gateway-restoration.json'),
            `${JSON.stringify({ restored: true, originalChaos }, null, 2)}\n`,
        )
    }
})

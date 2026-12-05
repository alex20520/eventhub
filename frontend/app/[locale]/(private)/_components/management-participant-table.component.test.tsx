import type { CancellationPayment, ManagementParticipants } from '@repo/api'

import { expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'

import { ManagementParticipantTable } from './management-participant-table'

const attempts = [
    [],
    ['pending'],
    ['failed', 'succeeded'],
    ['succeeded', 'failed'],
    ['succeeded', 'pending'],
    ['failed', 'expired'],
    ['succeeded', 'uncertain'],
    ['failed', 'created'],
    ['failed', 'succeeded', 'failed'],
] satisfies CancellationPayment['status'][][]

const data: ManagementParticipants = {
    event: {
        eventId: '23',
        title: 'Event',
        startsAt: '2026-12-12T07:00:00Z',
        endsAt: null,
        timezone: 'Europe/Moscow',
        capacity: 100,
        occupiedSeats: 9,
        published: true,
        warning: null,
        availability: {
            availableSeats: 91,
            canRegister: true,
            reason: null,
            calculatedAt: '2026-12-01T10:00:00Z',
        },
        features: { occupancySummaryAvailable: false },
    },
    pagination: { page: 1, pageSize: 20, totalItems: attempts.length },
    calculatedAt: '2026-12-01T10:00:00Z',
    items: attempts.map((statuses, index) => ({
        registrationId: `seat-${index}`,
        groupId: `group-${index}`,
        eventId: '23',
        participantName: `Participant ${index}`,
        participantEmail: `participant-${index}@example.test`,
        status: 'confirmed',
        createdAt: '2026-12-01T10:00:00Z',
        holdExpiresAt: null,
        amountMinor: 1000,
        currency: 'RUB',
        financial: null,
        payment: statuses.map((status, attempt) => ({
            paymentId: `payment-${statuses.length - attempt}`,
            status,
            amountMinor: 1000,
            currency: 'RUB',
            capturedAt: status === 'succeeded' ? '2026-12-02T10:00:00Z' : null,
            accountedAt: null,
            signedSuccessReceivedAt: null,
            reviewStatus: 'not_required',
        })),
        refund:
            index === 3
                ? [
                      {
                          refundId: 'refund-1',
                          paymentId: 'payment-2',
                          status: 'reserved',
                          reason: 'cancelled_share',
                          amountMinor: 1000,
                          currency: 'RUB',
                      },
                  ]
                : [],
        actions: { cancel: null },
    })),
}

it.each([
    ['admin', 'ru'],
    ['admin', 'en'],
    ['organizer', 'ru'],
    ['organizer', 'en'],
] as const)('показывает только последнюю попытку в порядке API: %s %s', async (scope, locale) => {
    const labels = getMessages(locale)
    const original = structuredClone(data)
    await render(<ManagementParticipantTable {...{ data, locale, scope }} page={1} status="all" />)

    try {
        for (const width of [390, 1440]) {
            await page.viewport(width, 900)

            for (const [index, statuses] of attempts.entries()) {
                const row = page.getByRole('row').nth(index + 1)
                await expect.element(row).toBeVisible()
                const cells = row.element().querySelectorAll('td')
                const payment = cells[5]!
                const latest = statuses.at(-1)
                const badges = payment.querySelectorAll('[data-slot="badge"]')
                expect(badges).toHaveLength(latest ? 1 : 0)
                expect(payment.lastElementChild?.textContent).toBe(
                    latest
                        ? labels.management.paymentStates[latest]
                        : labels.management.noOperations,
                )
                expect(cells[6]!.lastElementChild?.textContent).toBe(
                    index === 3
                        ? labels.cabinet.cancellationResult.refundStatuses.reserved
                        : labels.management.noOperations,
                )
            }
        }

        expect(data).toStrictEqual(original)
    } finally {
        await page.viewport(1280, 720)
    }
})

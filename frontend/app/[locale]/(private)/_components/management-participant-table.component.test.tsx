import type { CancellationPayment, ManagementParticipants } from '@repo/api'

import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { registrationCardHref } from '#/modules/management/participant-query'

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

afterEach(async () => {
    delete document.documentElement.dataset.theme
    await page.viewport(1280, 720)
})

const presentations = (['organizer', 'admin'] as const).flatMap((scope) =>
    (['ru', 'en'] as const).flatMap((locale) =>
        (['light', 'dark'] as const).map((theme) => ({ scope, locale, theme })),
    ),
)

function expectParticipantTypography(table: Element) {
    for (const element of table.querySelectorAll('th, td, p, a, span, time, td > div')) {
        const style = getComputedStyle(element)
        expect(style.fontSize).toBe('12px')
        expect(style.lineHeight).toBe('18px')
    }

    for (const element of table.querySelectorAll('th, [aria-hidden="true"], [data-slot="badge"]')) {
        expect(getComputedStyle(element).fontWeight).toBe('700')
    }

    for (const element of table.querySelectorAll(
        'td, time, [data-typography-preset="table-secondary"], [data-typography-preset="technical-value"]',
    )) {
        expect(getComputedStyle(element).fontWeight).toBe('400')
    }

    for (const element of table.querySelectorAll(
        '[data-typography-preset="technical-value"], td a',
    )) {
        expect(getComputedStyle(element).fontFamily).toContain('mono')
    }
}

it.each(presentations)(
    'сохраняет 12/18 у всех данных, переносы, границу xl и доступность ссылки: $scope $locale $theme',
    async ({ locale, scope, theme }) => {
        document.documentElement.dataset.theme = theme
        const long = 'LongIdentifier'.repeat(12)
        const snapshot: ManagementParticipants = {
            ...data,
            items: data.items.slice(1, 4).map((seat, index) => ({
                ...seat,
                participantName: 'ДлинноеИмяParticipant'.repeat(6),
                participantEmail: `${long}@example.test`,
                registrationId: `${long}-${index}`,
                groupId: `group-${long}`,
                amountMinor: '9007199254740993',
                status: (['confirmed', 'pending_payment', 'cancelled'] as const)[index]!,
            })),
        }
        await render(
            <ManagementParticipantTable
                data={snapshot}
                {...{ locale, scope }}
                page={2}
                status="all"
            />,
        )
        const table = page.getByRole('table').element()
        const row = table.querySelector('tbody tr')!
        const labels = getMessages(locale).management

        for (const width of [320, 390, 768, 1279, 1280, 1440, 1920]) {
            await page.viewport(width, 1200)
            expect(getComputedStyle(table).display).toBe(width < 1280 ? 'block' : 'table')
            expect(getComputedStyle(row).display).toBe(width < 1280 ? 'block' : 'table-row')

            expectParticipantTypography(table)

            for (const element of table.querySelectorAll('td > div')) {
                expect(element.getBoundingClientRect().right).toBeLessThanOrEqual(width)
                expect(element.scrollWidth).toBeLessThanOrEqual(element.clientWidth + 1)
            }

            expect(row.textContent?.replaceAll(/\D/g, '')).toContain('9007199254740993')
            expect(table.textContent).toContain(labels.statuses.confirmed)
            expect(table.textContent).toContain(labels.statuses.pending_payment)
            expect(table.textContent).toContain(labels.statuses.cancelled)
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
            const links = page.getByRole('link').elements()
            expect(links).toHaveLength(scope === 'admin' ? snapshot.items.length : 0)

            for (const [index, link] of links.entries()) {
                expect(link.getBoundingClientRect().height).toBeGreaterThanOrEqual(44)
                expect(link.getBoundingClientRect().width).toBeGreaterThanOrEqual(44)
                expect(link.getAttribute('href')).toBe(
                    registrationCardHref(locale, snapshot.items[index]!.registrationId, 2, 'all'),
                )
            }

            for (const [index, link] of links.slice(0, -1).entries()) {
                link.focus()
                expect(document.activeElement).toBe(link)
                await userEvent.tab()
                expect(document.activeElement).toBe(links[index + 1])
            }
        }
    },
)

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

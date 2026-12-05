import type { ManagementEvent } from '@repo/api'

import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { EventsTable } from '#/modules/management/events-table'
import { EventsWorkspace } from '#/modules/management/events-workspace'
import { ManagementMetrics } from '#/modules/management/metrics'
import { ManagementScreenHeader } from '#/modules/management/screen-header'

const event: ManagementEvent = {
    eventId: 'management-event-with-a-very-long-identifier-without-breaks-1234567890',
    title: 'Длинное название рабочего мероприятия / A long management event title',
    startsAt: '2026-12-01T10:00:00Z',
    timezone: 'Europe/Moscow',
    endsAt: null,
    capacity: 2,
    occupiedSeats: 3,
    features: { occupancySummaryAvailable: true },
    published: false,
    warning: { code: 'capacity_conflict', occupiedSeats: 3, capacity: 2 },
    availability: {
        availableSeats: 0,
        canRegister: false,
        reason: 'capacity_conflict',
        calculatedAt: '2026-12-01T10:00:00Z',
    },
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

function expectMetricTypography(container: HTMLElement) {
    for (const element of container.querySelectorAll('dt')) {
        expect(getComputedStyle(element).fontWeight).toBe('400')
        expect(getComputedStyle(element).fontSize).toBe('14px')
    }

    for (const element of container.querySelectorAll('dd')) {
        const style = getComputedStyle(element)
        expect(style.fontWeight).toBe('400')
        expect(style.fontFamily).toContain('Prata')
        expect(style.fontSize).toBe(window.innerWidth < 768 ? '28px' : '30px')
    }

    for (const card of container.querySelectorAll('[data-slot="card"]')) {
        expect(getComputedStyle(card).paddingTop).toBe('24px')
        expect(getComputedStyle(card).paddingBottom).toBe('24px')
        expect(getComputedStyle(card.firstElementChild!).paddingLeft).toBe('24px')
    }
}

it.each(presentations)(
    'использует общие роли, переносы и прежнюю границу lg: $scope $locale $theme',
    async ({ locale, scope, theme }) => {
        document.documentElement.dataset.theme = theme
        const labels = getMessages(locale).management
        const screen = await render(
            <main className="mx-auto max-w-7xl p-4">
                <EventsWorkspace currentPage="events" {...{ scope, locale }}>
                    <ManagementScreenHeader
                        title={labels[scope]}
                        eyebrow={labels.workspace[scope]}
                        description={labels.eventsDescription[scope]}
                        actions={null}
                    />
                    <ManagementMetrics
                        locale={locale}
                        metrics={[
                            [labels.occupiedSeats, 3],
                            [labels.capacity, 2],
                        ]}
                    />
                    <EventsTable
                        {...{ scope, locale }}
                        items={[event]}
                        bitrixAdminUrl="https://bitrix.example/bitrix/admin/"
                    />
                </EventsWorkspace>
            </main>,
        )
        const table = page.getByRole('table').element()
        const title = page.getByRole('heading', { level: 1 }).element()
        const eventTitle = page.getByRole('heading', { level: 2 }).element()
        const warning = page.getByText(labels.capacityPreserved, { exact: false }).element()

        for (const width of [320, 390, 768, 1023, 1024, 1440, 1920]) {
            await page.viewport(width, 1200)
            expect(getComputedStyle(table).display).toBe(width < 1024 ? 'block' : 'table')
            expect(getComputedStyle(table.querySelector('thead')!).display).toBe(
                width < 1024 ? 'none' : 'table-header-group',
            )
            expect(getComputedStyle(title).fontFamily).toContain('Prata')
            expect(Number.parseFloat(getComputedStyle(title).fontSize)).toBeCloseTo(
                Math.min(52, Math.max(32, width * 0.04)),
            )
            for (const secondary of table.querySelectorAll('[data-typography-preset="table-secondary"]')) {
                expect(getComputedStyle(secondary).fontSize).toBe('12px')
            }

            for (const element of [
                table,
                eventTitle,
                warning,
                ...screen.container.querySelectorAll(
                    '[data-slot="badge"], time, [data-slot="breadcrumb-page"]',
                ),
            ]) {
                const style = getComputedStyle(element)
                expect(style.fontSize).toBe('14px')
                expect(style.lineHeight).toBe('20px')
                expect(style.fontFamily).toContain('Manrope')
            }

            for (const element of screen.container.querySelectorAll(
                '[data-typography-preset="technical-value"]',
            )) {
                expect(getComputedStyle(element).fontSize).toBe('14px')
                expect(getComputedStyle(element).lineHeight).toBe('20px')
                expect(getComputedStyle(element).fontFamily).toContain('mono')
            }

            expectMetricTypography(screen.container)
            const action = page
                .getByRole('link', { name: `${labels.participants}: ${event.title}`, exact: true })
                .element()
            expect(action.getBoundingClientRect().height).toBeGreaterThanOrEqual(44)
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
        }
    },
)

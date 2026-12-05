import type { EmployeeOccupancySummary } from '@repo/api'

import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { EmployeeSummary } from '#/modules/management/employee-summary'
import { ManagementScreenHeader } from '#/modules/management/screen-header'

const snapshot: EmployeeOccupancySummary = {
    eventId: '019b1000-0000-7000-8000-000000000001',
    capacity: 10,
    confirmedSeats: 11,
    heldSeats: 2,
    occupiedSeats: 13,
    availableSeats: 0,
    capacityConflict: true,
    calculatedAt: '2026-12-05T10:15:30.123456Z',
}

function valueFor(label: string) {
    const term = [...document.querySelectorAll('dt')].find((item) => item.textContent === label)
    return term?.nextElementSibling
}

afterEach(async () => {
    delete document.documentElement.dataset.theme
    await page.viewport(1280, 720)
})

it('показывает новый серверный снимок без истёкшей брони и без пересчёта занятости', async () => {
    const labels = getMessages('ru').management
    const screen = await render(<EmployeeSummary data={snapshot} locale="ru" />)
    expect(valueFor(labels.summaryHeld)).toHaveTextContent('2')
    await screen.rerender(
        <EmployeeSummary
            locale="ru"
            data={{
                ...snapshot,
                heldSeats: 0,
                occupiedSeats: 11,
                calculatedAt: '2026-12-05T10:16:00Z',
            }}
        />,
    )
    expect(valueFor(labels.summaryHeld)).toHaveTextContent('0')
    expect(valueFor(labels.occupiedSeats)).toHaveTextContent('11')
    expect(valueFor(labels.summaryCalculatedAt)?.querySelector('time')).toHaveAttribute(
        'datetime',
        '2026-12-05T10:16:00Z',
    )

    await screen.rerender(<EmployeeSummary locale="ru" data={{ ...snapshot, occupiedSeats: 17 }} />)
    expect(valueFor(labels.occupiedSeats)).toHaveTextContent('17')
    expect(valueFor(labels.capacity)).toHaveTextContent('10')
    expect(valueFor(labels.available)).toHaveTextContent('0')
    expect(page.getByRole('alert').element().textContent).toContain('(17 / 10)')
})

it('показывает серверный признак конфликта независимо от сравнения счётчиков', async () => {
    const labels = getMessages('en').management
    const screen = await render(
        <EmployeeSummary locale="en" data={{ ...snapshot, occupiedSeats: 9 }} />,
    )
    expect(page.getByRole('alert').element().textContent).toContain(labels.capacityConflict)
    await screen.rerender(
        <EmployeeSummary locale="en" data={{ ...snapshot, capacityConflict: false }} />,
    )
    await expect.element(page.getByText(labels.summaryNoConflict)).toBeVisible()
    await expect.element(page.getByRole('alert')).not.toBeInTheDocument()
})

const presentations = (['ru', 'en'] as const).flatMap((locale) =>
    (['light', 'dark'] as const).flatMap((theme) =>
        [320, 390, 768, 1440, 1920].map((width) => ({ locale, theme, width })),
    ),
)

it.each(presentations)(
    'использует общие роли и отступы без персональных данных: $locale $theme $width',
    async ({ locale, theme, width }) => {
        document.documentElement.dataset.theme = theme
        await page.viewport(width, 900)
        const labels = getMessages(locale).management
        const privateExtras = {
            ...snapshot,
            eventId: `${snapshot.eventId}-long-identifier-without-breaks-1234567890`,
            email: 'secret@example.test',
            name: 'SECRET NAME',
            paymentUrl: 'https://secret.test/pay',
            registrationId: 'SECRET SEAT',
        }
        const screen = await render(
            <main className="mx-auto grid max-w-7xl gap-6 p-4">
                <ManagementScreenHeader
                    eyebrow={labels.summaryEmployee}
                    title={labels.occupancySummary}
                    description={labels.summaryDescription}
                    actions={null}
                />
                <EmployeeSummary locale={locale} data={privateExtras} />
            </main>,
        )

        for (const [label, expected] of [
            [labels.eventId, privateExtras.eventId],
            [labels.capacity, '10'],
            [labels.summaryConfirmed, '11'],
            [labels.summaryHeld, '2'],
            [labels.occupiedSeats, '13'],
            [labels.available, '0'],
        ] as const) {
            expect(valueFor(label)).toHaveTextContent(expected)
            expect(valueFor(label)?.getBoundingClientRect().right).toBeLessThanOrEqual(width)
        }

        expect(valueFor(labels.summaryCalculatedAt)?.textContent).toContain('UTC')
        expect(valueFor(labels.summaryCalculatedAt)?.querySelector('time')).toHaveAttribute(
            'datetime',
            snapshot.calculatedAt,
        )
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
        expect(screen.container.textContent).not.toMatch(
            /SECRET|secret@example.test|https:\/\/secret.test/,
        )
        expect(screen.container.querySelector('a, table')).toBeNull()
        await expect.element(page.getByText(labels.summarySnapshot)).toBeVisible()
        expect(screen.container.querySelector('button')).toBeNull()

        for (const element of screen.container.querySelectorAll(
            'dt:not([data-typography-preset="metric-label"]), dd:not([data-typography-preset="metric-value"]), time, p, strong, [role="alert"]',
        )) {
            const style = getComputedStyle(element)
            expect(style.fontSize).toBe('14px')
            expect(style.lineHeight).toBe('20px')
            expect(style.fontFamily).toContain('Manrope')
            expect(style.fontWeight).toBe(
                element.matches('[data-typography-preset="label"], strong') ? '700' : '400',
            )
        }

        const identifier = valueFor(labels.eventId)!.firstElementChild!
        expect(getComputedStyle(identifier).fontFamily).toContain('mono')
        expect(getComputedStyle(identifier).fontSize).toBe('14px')
        expect(getComputedStyle(identifier).lineHeight).toBe('20px')

        for (const card of screen.container.querySelectorAll('[data-slot="card"]')) {
            const padding = card.querySelector('[data-typography-preset="metric-value"]') ? '24px' : '16px'
            expect(getComputedStyle(card).paddingTop).toBe(padding)
            expect(getComputedStyle(card).paddingBottom).toBe(padding)
            expect(getComputedStyle(card.firstElementChild!).paddingLeft).toBe(padding)
            expect(getComputedStyle(card.firstElementChild!).paddingRight).toBe(padding)
        }

        expect(getComputedStyle(page.getByRole('region').element()).gap).toBe('16px')
    },
)

import type { EmployeeOccupancySummary } from '@repo/api'

import { QueryClient } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { EmployeeSummaryReader } from '#/modules/management/employee-summary-reader'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, testSession } from '#/tests/participant-query-harness'
import { ManagementParticipantsReader } from '@/[locale]/(private)/_components/management-participants-reader'

const snapshot: EmployeeOccupancySummary = {
    eventId: 'event-42',
    capacity: 2,
    confirmedSeats: 2,
    heldSeats: 1,
    occupiedSeats: 3,
    availableSeats: 0,
    capacityConflict: true,
    calculatedAt: '2026-12-05T12:00:00Z',
}
const session = testSession('019b1000-0000-7000-8000-000000000001')
const labels = getMessages('en').management
const clients: QueryClient[] = []

function clientWithSnapshot() {
    const client = new QueryClient()
    clients.push(client)
    client.setQueryData(
        participantKeys.employeeSummary(session.ownerUserId, snapshot.eventId),
        snapshot,
    )
    return client
}

afterEach(async () => {
    for (const client of clients.splice(0)) {
        client.clear()
    }

    sessionStorage.clear()
    delete document.documentElement.dataset.theme
    await page.viewport(1280, 720)
})

it('focus заменяет снимок без ручного обновления; технический сбой сохраняет снимок и даёт повтор', async () => {
    const client = clientWithSnapshot()
    const pending = Promise.withResolvers<Response>()
    vi.mocked(fetch).mockReturnValueOnce(pending.promise)
    await render(
        <ParticipantSessionContext value={session}>
            <EmployeeSummaryReader locale="en" eventId={snapshot.eventId} />
        </ParticipantSessionContext>,
        client,
    )
    expect(fetch).not.toHaveBeenCalled()
    await expect.element(page.getByRole('button')).not.toBeInTheDocument()
    globalThis.dispatchEvent(new Event('focus'))
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    await vi.waitFor(() => expect(document.querySelector('[aria-busy="true"]')).not.toBeNull())
    await expect.element(page.getByRole('button')).not.toBeInTheDocument()
    pending.resolve(
        Response.json({ ...snapshot, calculatedAt: '2026-12-05T12:01:00Z', heldSeats: 0 }),
    )
    await vi.waitFor(() =>
        expect(document.querySelector('time')).toHaveAttribute('datetime', '2026-12-05T12:01:00Z'),
    )
    vi.mocked(fetch).mockResolvedValueOnce(new Response(null, { status: 503 }))
    globalThis.dispatchEvent(new Event('focus'))
    await expect.element(page.getByText(labels.summaryStale)).toBeVisible()
    await expect.element(page.getByRole('region', { name: labels.occupancySummary })).toBeVisible()
    expect(document.querySelector('time')).toHaveAttribute('datetime', '2026-12-05T12:01:00Z')
    expect(fetch).toHaveBeenCalledTimes(2)

    const retry = page.getByRole('button', { name: labels.retry, exact: true })
    const retried = Promise.withResolvers<Response>()
    vi.mocked(fetch).mockReturnValueOnce(retried.promise)
    await userEvent.keyboard('{Tab}')
    await expect.element(retry).toHaveFocus()
    expect(getComputedStyle(retry.element()).outlineStyle).not.toBe('none')
    expect(retry.element().getBoundingClientRect().height).toBeGreaterThanOrEqual(44)
    await userEvent.keyboard('{Enter}')
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.summaryRefreshing)
    await expect.element(retry).toHaveFocus()
    globalThis.dispatchEvent(new Event('focus'))
    expect(fetch).toHaveBeenCalledTimes(3)
    retried.resolve(Response.json({ ...snapshot, calculatedAt: '2026-12-05T12:02:00Z' }))
    await vi.waitFor(() =>
        expect(document.querySelector('time')).toHaveAttribute('datetime', '2026-12-05T12:02:00Z'),
    )
    await expect.element(page.getByRole('button')).not.toBeInTheDocument()
    await expect.element(page.getByText(labels.summaryStale)).not.toBeInTheDocument()
})

it.each([
    [403, 'feature_access_denied', labels.summaryForbidden],
    [404, 'feature_not_available', labels.summaryUnavailable],
] as const)(
    'отказ %s скрывает сводку и ссылку, сохраняет список и обязательное предупреждение',
    async (status, code, message) => {
        const client = clientWithSnapshot()
        client.setQueryData(
            participantKeys.managementParticipants(
                session.ownerUserId,
                'organizer',
                'en',
                snapshot.eventId,
                1,
                'confirmed',
            ),
            {
                event: {
                    eventId: snapshot.eventId,
                    title: 'Working event',
                    startsAt: '2026-12-12T10:00:00Z',
                    timezone: 'UTC',
                    capacity: 2,
                    occupiedSeats: 3,
                    availability: { availableSeats: 0 },
                    features: { occupancySummaryAvailable: true },
                    warning: { code: 'capacity_conflict', capacity: 2, occupiedSeats: 3 },
                },
                items: [
                    {
                        participantName: 'Anna',
                        participantEmail: 'allowed@example.test',
                        registrationId: 'seat',
                        groupId: 'group',
                        status: 'confirmed',
                        createdAt: '2026-12-01T10:00:00Z',
                        amountMinor: 0,
                        currency: null,
                        financial: null,
                        payment: [],
                        refund: [],
                    },
                ],
                pagination: { page: 1, pageSize: 20, totalItems: 1 },
            },
        )
        vi.mocked(fetch).mockResolvedValueOnce(Response.json({ error: { code } }, { status }))
        await render(
            <ParticipantSessionContext value={session}>
                <ManagementParticipantsReader
                    scope="organizer"
                    locale="en"
                    eventId={snapshot.eventId}
                />
                <EmployeeSummaryReader locale="en" eventId={snapshot.eventId} />
            </ParticipantSessionContext>,
            client,
        )
        await expect
            .element(page.getByRole('link', { name: labels.occupancySummary }))
            .toBeVisible()
        void client.refetchQueries({
            queryKey: participantKeys.employeeSummary(session.ownerUserId, snapshot.eventId),
        })
        await expect.element(page.getByText(message)).toBeVisible()
        await expect
            .element(page.getByRole('region', { name: labels.occupancySummary }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('link', { name: labels.occupancySummary }))
            .not.toBeInTheDocument()
        await expect.element(page.getByText('allowed@example.test', { exact: false })).toBeVisible()
        await expect.element(page.getByText(labels.capacityConflict, { exact: true })).toBeVisible()
        expect(fetch).toHaveBeenCalledTimes(1)
        expect(vi.mocked(fetch).mock.calls[0]?.[0]).toBe(
            '/api/participant/management-events/event-42/occupancy-summary',
        )
    },
)

it('401 через общую сессию скрывает закрытую сводку, очищает кэш и предлагает вход', async () => {
    sessionStorage.clear()
    const client = clientWithSnapshot()
    vi.mocked(fetch).mockImplementation(async (url) =>
        url === '/api/participant/session'
            ? Response.json({
                  user: { id: session.ownerUserId, email: 'employee@example.test' },
                  expiresAt: '2099-12-01T00:00:00Z',
              })
            : new Response(null, { status: 401 }),
    )
    const { auth } = getMessages('en')
    await render(
        <ParticipantSessionBoundary
            labels={auth}
            expectedOwnerUserId={session.ownerUserId}
            authHref="/en/auth"
            returnPath="/en/management/events/event-42/occupancy-summary"
        >
            <EmployeeSummaryReader locale="en" eventId={snapshot.eventId} />
        </ParticipantSessionBoundary>,
        client,
    )
    await expect.element(page.getByRole('region', { name: labels.occupancySummary })).toBeVisible()
    await expect
        .element(page.getByRole('button', { name: labels.summaryRefresh }))
        .not.toBeInTheDocument()
    globalThis.dispatchEvent(new Event('focus'))
    await expect.element(page.getByText(auth.sessionExpired)).toBeVisible()
    await expect
        .element(page.getByRole('link', { name: auth.eyebrow }))
        .toHaveAttribute('href', '/en/auth')
    await expect
        .element(page.getByRole('region', { name: labels.occupancySummary }))
        .not.toBeInTheDocument()
    expect(
        client.getQueryData(participantKeys.employeeSummary(session.ownerUserId, snapshot.eventId)),
    ).toBeUndefined()
    expect(
        vi.mocked(fetch).mock.calls.filter(([url]) => url !== '/api/participant/session'),
    ).toHaveLength(1)
})

const presentations = (['ru', 'en'] as const).flatMap((locale) =>
    (['light', 'dark'] as const).flatMap((theme) =>
        [390, 1440].map((width) => ({ locale, theme, width })),
    ),
)

function expectStateTypography(element: HTMLElement) {
    const style = getComputedStyle(element)
    expect(style.fontSize).toBe('14px')
    expect(style.lineHeight).toBe('20px')
    expect(style.fontFamily).toContain('Manrope')
    expect(style.fontWeight).toBe('400')
}

function expectAlertTypography(element: HTMLElement) {
    expectStateTypography(element)
    const style = getComputedStyle(element)
    expect(style.paddingTop).toBe('16px')
    expect(style.paddingRight).toBe('16px')
    expect(style.paddingBottom).toBe('16px')
    expect(style.paddingLeft).toBe('16px')
}

it.each(presentations)(
    'сохраняет общие стили loading/error/stale/denied/feature off: $locale $theme $width',
    async ({ locale, theme, width }) => {
        document.documentElement.dataset.theme = theme
        await page.viewport(width, 1200)
        const messages = getMessages(locale).management
        const client = new QueryClient()
        clients.push(client)
        const pending = Promise.withResolvers<Response>()
        vi.mocked(fetch).mockReturnValueOnce(pending.promise)
        await render(
            <main className="p-4">
                <ParticipantSessionContext value={session}>
                    <EmployeeSummaryReader locale={locale} eventId={snapshot.eventId} />
                </ParticipantSessionContext>
            </main>,
            client,
        )
        await expect.element(page.getByRole('status')).toHaveTextContent(messages.summaryRefreshing)
        expectStateTypography(page.getByRole('status').element())
        await expect.element(page.getByRole('button')).not.toBeInTheDocument()

        pending.resolve(new Response(null, { status: 503 }))
        await expect.element(page.getByRole('alert')).toHaveTextContent(messages.summaryFailed)
        expectAlertTypography(page.getByRole('alert').element())
        const retry = page.getByRole('button', { name: messages.retry, exact: true })
        await expect.element(retry).toBeVisible()
        expect(getComputedStyle(retry.element()).fontSize).toBe('14px')
        expect(getComputedStyle(retry.element()).lineHeight).toBe('20px')

        const recovered = Promise.withResolvers<Response>()
        vi.mocked(fetch).mockReturnValueOnce(recovered.promise)
        retry.element().dispatchEvent(new MouseEvent('click', { bubbles: true }))
        await expect.element(page.getByRole('status')).toHaveTextContent(messages.summaryRefreshing)
        expectStateTypography(page.getByRole('status').element())
        recovered.resolve(Response.json({ ...snapshot, capacityConflict: false }))
        await expect.element(page.getByRole('region')).toBeVisible()
        await expect.element(page.getByRole('button')).not.toBeInTheDocument()

        vi.mocked(fetch).mockResolvedValueOnce(new Response(null, { status: 503 }))
        globalThis.dispatchEvent(new Event('focus'))
        await expect.element(page.getByRole('alert')).toHaveTextContent(messages.summaryStale)
        expectAlertTypography(page.getByRole('alert').element())
        await expect.element(page.getByRole('region')).toBeVisible()

        for (const [code, message] of [
            ['feature_access_denied', messages.summaryForbidden],
            ['feature_not_available', messages.summaryUnavailable],
            ['event_not_found', messages.missingEvent],
        ] as const) {
            client.setQueryData(
                participantKeys.employeeSummary(session.ownerUserId, snapshot.eventId),
                code,
            )
            await expect.element(page.getByRole('alert')).toHaveTextContent(message)
            expectAlertTypography(page.getByRole('alert').element())
            await expect.element(page.getByRole('region')).not.toBeInTheDocument()
            await expect.element(page.getByRole('button')).not.toBeInTheDocument()
            expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
        }

        expect(fetch).toHaveBeenCalledTimes(3)
        expect(getComputedStyle(document.querySelector('[aria-busy]')!).gap).toBe('24px')
    },
)

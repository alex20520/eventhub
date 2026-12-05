import type { EmployeeOccupancySummary } from '@repo/api'

import { QueryClient } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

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

afterEach(() => {
    for (const client of clients.splice(0)) {
        client.clear()
    }

    sessionStorage.clear()
})

it('ручное обновление и focus заменяют снимок; технический сбой видимо сохраняет прежний', async () => {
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
    page.getByRole('button', { name: labels.summaryRefresh })
        .element()
        .dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.summaryRefreshing)
    globalThis.dispatchEvent(new Event('focus'))
    expect(fetch).toHaveBeenCalledTimes(1)
    pending.resolve(
        Response.json({ ...snapshot, calculatedAt: '2026-12-05T12:01:00Z', heldSeats: 0 }),
    )
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.summaryLoaded)
    expect(document.querySelector('time')).toHaveAttribute('datetime', '2026-12-05T12:01:00Z')
    vi.mocked(fetch).mockResolvedValueOnce(new Response(null, { status: 503 }))
    globalThis.dispatchEvent(new Event('focus'))
    await expect.element(page.getByText(labels.summaryStale)).toBeVisible()
    await expect.element(page.getByRole('region', { name: labels.occupancySummary })).toBeVisible()
    expect(document.querySelector('time')).toHaveAttribute('datetime', '2026-12-05T12:01:00Z')
    expect(fetch).toHaveBeenCalledTimes(2)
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
        page.getByRole('button', { name: labels.summaryRefresh })
            .element()
            .dispatchEvent(new MouseEvent('click', { bubbles: true }))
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
    await expect.element(page.getByRole('button', { name: labels.summaryRefresh })).toBeVisible()
    page.getByRole('button', { name: labels.summaryRefresh })
        .element()
        .dispatchEvent(new MouseEvent('click', { bubbles: true }))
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

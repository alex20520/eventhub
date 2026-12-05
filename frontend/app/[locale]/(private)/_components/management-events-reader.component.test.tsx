import { expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { expectPaginationSpacing } from '#/tests/pagination-spacing'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'

import { ManagementEventsReader } from './management-events-reader'

const session = testSession('organizer')
const read = vi.fn(async () => new Response(null, { status: 403 }))
const context = { ...session, runProtected: read }
const refresh = vi.fn()
const focusedSession = { ...session, runProtected: refresh }

it.each([
    ['organizer', 'ru'],
    ['organizer', 'en'],
    ['admin', 'ru'],
    ['admin', 'en'],
] as const)(
    'при возврате фокуса заменяет счётчик и пагинацию свежим снимком: %s %s',
    async (scope, locale) => {
        const labels = getMessages(locale).management
        refresh
            .mockReset()
            .mockResolvedValueOnce(
                Response.json({ items: [], pagination: { page: 1, pageSize: 20, totalItems: 0 } }),
            )
        await render(
            <ParticipantSessionContext.Provider value={focusedSession}>
                <TestQuerySnapshot
                    queryKey={participantKeys.managementEvents(
                        session.ownerUserId,
                        scope,
                        locale,
                        1,
                    )}
                    data={{ items: [], pagination: { page: 1, pageSize: 20, totalItems: 21 } }}
                >
                    <ManagementEventsReader scope={scope} locale={locale} page={1} />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const pagination = page.getByRole('navigation', { name: labels.pagination })
        await expect
            .element(page.getByText(`${labels.totalEvents}: 21`, { exact: true }))
            .toBeVisible()
        await expect.element(pagination.getByRole('link', { name: labels.next })).toBeVisible()
        expect(refresh).not.toHaveBeenCalled()
        globalThis.dispatchEvent(new Event('focus'))
        await expect
            .element(page.getByText(`${labels.totalEvents}: 0`, { exact: true }))
            .toBeVisible()
        await expect
            .element(pagination.getByRole('link', { name: labels.next }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.refresh }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.retry }))
            .not.toBeInTheDocument()
        expect(refresh).toHaveBeenCalledTimes(1)
    },
)

it.each([
    ['organizer', 'ru'],
    ['organizer', 'en'],
    ['admin', 'ru'],
    ['admin', 'en'],
] as const)('убирает загруженное событие после отзыва роли: %s %s', async (scope, locale) => {
    const labels = getMessages(locale).management
    const title = 'Событие организатора'
    await render(
        <ParticipantSessionContext.Provider value={context}>
            <TestQuerySnapshot
                queryKey={participantKeys.managementEvents(session.ownerUserId, scope, locale, 1)}
                data={{
                    items: [
                        {
                            eventId: '1',
                            title,
                            startsAt: '2026-12-01T10:00:00Z',
                            timezone: 'UTC',
                            endsAt: null,
                            capacity: 2,
                            occupiedSeats: 3,
                            features: { occupancySummaryAvailable: false },
                            published: true,
                            warning: { code: 'capacity_conflict', occupiedSeats: 3, capacity: 2 },
                            availability: {
                                availableSeats: 0,
                                canRegister: false,
                                reason: 'capacity_conflict',
                                calculatedAt: '2026-12-01T10:00:00Z',
                            },
                        },
                    ],
                    pagination: { page: 1, pageSize: 20, totalItems: 1 },
                }}
            >
                <ManagementEventsReader
                    scope={scope}
                    locale={locale}
                    page={1}
                    bitrixAdminUrl="https://bitrix.example/bitrix/admin/"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
    )
    const internalLink = page.getByRole('link', { name: title, exact: true })
    await expect
        .element(internalLink)
        .toHaveAttribute('href', `/${locale}/${scope}/events/1/participants`)
    await expect.element(internalLink).not.toHaveAttribute('target')
    const row = page.getByRole('heading', { name: title })
    await expect.element(row).toBeVisible()
    const bitrix = page.getByRole('link', { name: labels.openBitrix })
    await expect.element(bitrix).toHaveAttribute('href', 'https://bitrix.example/bitrix/admin/')
    await expect.element(bitrix).toHaveAttribute('target', '_blank')
    await expect.element(bitrix).toHaveAttribute('rel', 'noopener noreferrer')
    await expect.element(bitrix).toHaveAttribute('referrerpolicy', 'no-referrer')
    await expect
        .element(page.getByText(labels.conflict, { exact: false }))
        .toHaveTextContent(
            `${labels.conflict} (3 / 2). ${labels.available}: 0. ${labels.capacityPreserved} ${labels.openBitrix}`,
        )
    await expect.element(page.getByRole('button', { name: labels.refresh })).not.toBeInTheDocument()
    globalThis.dispatchEvent(new Event('focus'))
    await expect.element(page.getByRole('alert')).toHaveTextContent(labels.forbidden)
    await expect.element(row).not.toBeInTheDocument()
    expect(read).toHaveBeenCalledWith(session.ownerUserId, expect.any(Function), {
        waitForIdle: true,
    })
})

it.each([
    ['organizer', 'ru'],
    ['organizer', 'en'],
    ['admin', 'ru'],
    ['admin', 'en'],
] as const)(
    'автоматически обновляет список и повторяет чтение после ошибки: %s %s',
    async (scope, locale) => {
        const labels = getMessages(locale).management
        refresh
            .mockReset()
            .mockResolvedValueOnce(new Response(null, { status: 503 }))
            .mockResolvedValueOnce(
                Response.json({ items: [], pagination: { page: 1, pageSize: 20, totalItems: 0 } }),
            )
        await render(
            <ParticipantSessionContext.Provider value={focusedSession}>
                <TestQuerySnapshot
                    queryKey={participantKeys.managementEvents(
                        session.ownerUserId,
                        scope,
                        locale,
                        1,
                    )}
                    data={{ items: [], pagination: { page: 1, pageSize: 20, totalItems: 0 } }}
                >
                    <ManagementEventsReader scope={scope} locale={locale} page={1} />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const emptyMessage = scope === 'organizer' ? labels.unassigned : labels.empty
        await expect.element(page.getByText(emptyMessage)).toBeVisible()
        await expect
            .element(page.getByRole('button', { name: labels.refresh }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.retry }))
            .not.toBeInTheDocument()
        expect(refresh).not.toHaveBeenCalled()
        globalThis.dispatchEvent(new Event('focus'))
        await expect.element(page.getByRole('alert')).toHaveTextContent(labels.refreshFailed)
        expect(refresh).toHaveBeenCalledTimes(1)
        await expect.element(page.getByText(emptyMessage)).toBeVisible()
        const retryButton = page
            .getByRole('button', { name: labels.retry })
            .element() as HTMLButtonElement
        retryButton.click()
        await expect.element(page.getByRole('alert')).not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.retry }))
            .not.toBeInTheDocument()
        await expect.element(page.getByText(emptyMessage)).toBeVisible()
        expect(refresh).toHaveBeenCalledTimes(2)
    },
)

it.each([
    ['organizer', 'ru'],
    ['organizer', 'en'],
    ['admin', 'ru'],
    ['admin', 'en'],
] as const)('показывает загрузку, первоначальную ошибку и повтор: %s %s', async (scope, locale) => {
    const labels = getMessages(locale).management
    const pending = Promise.withResolvers<Response>()
    refresh
        .mockReset()
        .mockReturnValueOnce(pending.promise)
        .mockResolvedValueOnce(
            Response.json({ items: [], pagination: { page: 1, pageSize: 20, totalItems: 0 } }),
        )
    await render(
        <ParticipantSessionContext.Provider value={focusedSession}>
            <ManagementEventsReader scope={scope} locale={locale} page={1} />
        </ParticipantSessionContext.Provider>,
    )
    await expect.element(page.getByRole('status')).toHaveTextContent(labels.loading)
    pending.resolve(new Response(null, { status: 503 }))
    await expect.element(page.getByRole('alert')).toHaveTextContent(labels.failed)
    const retryButton = page
        .getByRole('button', { name: labels.retry })
        .element() as HTMLButtonElement
    retryButton.click()
    await expect.element(page.getByRole('alert')).not.toBeInTheDocument()
    await expect
        .element(page.getByText(scope === 'organizer' ? labels.unassigned : labels.empty))
        .toBeVisible()
    expect(refresh).toHaveBeenCalledTimes(2)
})

it.each([
    ['admin', 'ru'],
    ['organizer', 'en'],
] as const)(
    'возвращает с пустой дальней страницы через общую пагинацию: %s %s',
    async (scope, locale) => {
        const labels = getMessages(locale)
        await render(
            <ParticipantSessionContext.Provider value={session}>
                <TestQuerySnapshot
                    queryKey={participantKeys.managementEvents(
                        session.ownerUserId,
                        scope,
                        locale,
                        7,
                    )}
                    data={{ items: [], pagination: { page: 7, pageSize: 20, totalItems: 0 } }}
                >
                    <ManagementEventsReader scope={scope} locale={locale} page={7} />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const pagination = page.getByRole('navigation', { name: labels.management.pagination })
        await expectPaginationSpacing(pagination.element())
        await expect.element(pagination).toHaveAttribute('data-slot', 'pagination')
        const first = labels.cabinet.pagePosition.replace('{page}', '1').replace('{pages}', '1')
        await expect
            .element(pagination.getByRole('link', { name: first }))
            .toHaveAttribute('href', `/${locale}/${scope}`)
        await expect
            .element(pagination.getByRole('link', { name: labels.management.previous }))
            .toHaveAttribute('href', `/${locale}/${scope}`)
        await expect
            .element(pagination.getByRole('link', { name: labels.management.next }))
            .not.toBeInTheDocument()
    },
)

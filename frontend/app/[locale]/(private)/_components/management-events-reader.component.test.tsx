import { expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'

import { ManagementEventsReader } from './management-events-reader'

const session = testSession('organizer')
const read = vi.fn(async () => new Response(null, { status: 403 }))
const context = { ...session, runProtected: read }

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
    await page.getByRole('button', { name: labels.refresh }).click()
    await expect.element(page.getByRole('alert')).toHaveTextContent(labels.forbidden)
    await expect.element(row).not.toBeInTheDocument()
    expect(read).toHaveBeenCalledWith(session.ownerUserId, expect.any(Function), {
        waitForIdle: true,
    })
})

const refresh = vi.fn(async () => new Response(null, { status: 503 }))
const focusedSession = { ...session, runProtected: refresh }

it('при возврате на вкладку перечитывает список и отличает отсутствие назначений от ошибки', async () => {
    const labels = getMessages('en').management
    await render(
        <ParticipantSessionContext.Provider value={focusedSession}>
            <TestQuerySnapshot
                queryKey={participantKeys.managementEvents(
                    session.ownerUserId,
                    'organizer',
                    'en',
                    1,
                )}
                data={{ items: [], pagination: { page: 1, pageSize: 20, totalItems: 0 } }}
            >
                <ManagementEventsReader scope="organizer" locale="en" page={1} />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
    )
    await expect.element(page.getByText(labels.unassigned)).toBeVisible()
    globalThis.dispatchEvent(new Event('focus'))
    await expect.element(page.getByRole('alert')).toHaveTextContent(labels.refreshFailed)
    expect(refresh).toHaveBeenCalledTimes(1)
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

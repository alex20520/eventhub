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

it('убирает загруженное событие после отзыва роли', async () => {
    const labels = getMessages('ru').management
    const title = 'Событие организатора'
    await render(
        <ParticipantSessionContext.Provider value={context}>
            <TestQuerySnapshot
                queryKey={participantKeys.managementEvents(
                    session.ownerUserId,
                    'organizer',
                    'ru',
                    1,
                )}
                data={{
                    items: [
                        {
                            eventId: '1',
                            title,
                            startsAt: '2026-12-01T10:00:00Z',
                            timezone: 'UTC',
                            published: true,
                            warning: { code: 'capacity_conflict', occupiedSeats: 3, capacity: 2 },
                            availability: { availableSeats: 0 },
                        },
                    ],
                    pagination: { page: 1, pageSize: 20, totalItems: 1 },
                }}
            >
                <ManagementEventsReader
                    scope="organizer"
                    locale="ru"
                    page={1}
                    bitrixAdminUrl="https://bitrix.example/bitrix/admin/"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
    )
    const row = page.getByRole('heading', { name: title })
    await expect.element(row).toBeVisible()
    await expect
        .element(page.getByRole('link', { name: labels.openBitrix }))
        .toHaveAttribute('href', 'https://bitrix.example/bitrix/admin/')
    await expect
        .element(page.getByText(labels.conflict, { exact: false }))
        .toHaveTextContent(
            `${labels.conflict} (3 / 2). ${labels.available}: 0. ${labels.openBitrix}`,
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

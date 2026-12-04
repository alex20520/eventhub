import { expect, it, vi } from 'vitest'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantHref } from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'

import { ManagementParticipantsReader } from './management-participants-reader'

const session = testSession('organizer')
const cases = ([403, 404, 503] as const).map((statusCode) => ({
    statusCode,
    context: {
        ...session,
        runProtected: vi.fn(async () => new Response(null, { status: statusCode })),
    },
}))

it.each(cases)(
    'различает отказ и техническую ошибку при ответе $statusCode',
    async ({ context, statusCode }) => {
        const labels = getMessages('ru').management
        await render(
            <ParticipantSessionContext.Provider value={context}>
                <TestQuerySnapshot
                    queryKey={participantKeys.managementParticipants(
                        session.ownerUserId,
                        'organizer',
                        'ru',
                        '23',
                        1,
                        'confirmed',
                    )}
                    data={{
                        event: { title: 'Митап', timezone: 'Europe/Moscow' },
                        items: [
                            {
                                registrationId: 'seat',
                                groupId: 'group',
                                createdAt: '2026-01-01T10:00:00Z',
                                amountMinor: 0,
                                currency: null,
                                payment: [],
                                refund: [],
                                financial: null,
                                participantName: 'Анна',
                                participantEmail: 'participant@example.test',
                                status: 'confirmed',
                            },
                        ],
                        pagination: { pageSize: 20, totalItems: 1 },
                    }}
                >
                    <ManagementParticipantsReader
                        scope="organizer"
                        locale="ru"
                        eventId="23"
                        page={1}
                        status="confirmed"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const participant = page.getByText('participant@example.test', { exact: false })
        await expect.element(participant).toBeVisible()
        await page.getByRole('button', { name: labels.refreshParticipants }).click()
        const message = {
            403: labels.forbidden,
            404: labels.missingEvent,
            503: labels.participantsStale,
        }[statusCode]
        await expect.element(page.getByRole('alert')).toHaveTextContent(message)
        expect(participant.query() !== null).toBe(statusCode === 503)
    },
)

it.each([
    ['ru', 'dark'],
    ['en', 'light'],
    ['ru', 'light'],
    ['en', 'dark'],
] as const)(
    'показывает отдельные места, деньги и пояс без прокрутки страницы: %s %s',
    async (locale, theme) => {
        const labels = getMessages(locale)
        const email = `${'long'.repeat(22)}@example.test`
        const seat = {
            participantEmail: email,
            participantName: 'A'.repeat(90),
            groupId: 'one-group',
            registrationId: 'first',
            createdAt: '2026-01-02T03:04:00Z',
            amountMinor: '9007199254740993',
            currency: 'RUB',
            status: 'cancelled',
            payment: [{ paymentId: 'p', status: 'succeeded' }],
            refund: [{ refundId: 'r', status: 'reserved' }],
            financial: null,
        }
        const zone = locale === 'ru' ? 'Asia/Vladivostok' : 'America/New_York'
        const expectedTime = new Intl.DateTimeFormat(locale, {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone: zone,
        }).format(new Date(seat.createdAt))
        await render(
            <main data-theme={theme}>
                <ParticipantSessionContext.Provider value={session}>
                    <TestQuerySnapshot
                        queryKey={participantKeys.managementParticipants(
                            session.ownerUserId,
                            'organizer',
                            locale,
                            '23',
                            2,
                            'all',
                        )}
                        data={{
                            event: { title: 'Event', timezone: zone },
                            items: [
                                seat,
                                {
                                    ...seat,
                                    registrationId: 'second',
                                    status: 'expired',
                                    amountMinor: 0,
                                    currency: null,
                                    payment: [],
                                    refund: [],
                                },
                            ],
                            pagination: { pageSize: 20, totalItems: 42 },
                        }}
                    >
                        <ManagementParticipantsReader
                            scope="organizer"
                            locale={locale}
                            eventId="23"
                            page={2}
                            status="all"
                        />
                    </TestQuerySnapshot>
                </ParticipantSessionContext.Provider>
            </main>,
        )
        const rows = page.getByRole('row')
        expect(rows.nth(1).element().querySelector('time')?.textContent).toBe(expectedTime)
        expect(rows.nth(1).element().textContent).toContain(zone)
        expect(rows.nth(1).element().textContent).toContain(
            labels.cabinet.cancellationResult.refundStatuses.reserved,
        )
        expect(rows.nth(1).element().textContent?.replaceAll(/\D/g, '')).toContain(
            '9007199254740993',
        )
        expect(rows.nth(2).element().textContent).toContain(labels.booking.free)
        await expect
            .element(page.getByRole('link', { name: labels.management.statuses.expired }))
            .toHaveAttribute('href', participantHref('organizer', locale, '23', 1, 'expired'))

        try {
            for (const width of [320, 390, 768, 1440, 1920]) {
                await page.viewport(width, 900)
                await expect.element(rows.nth(1)).toBeVisible()
                expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(window.innerWidth)
            }
        } finally {
            await page.viewport(1280, 720)
        }
    },
)

it('показывает конфликт при пустой дальней странице и сохраняет клавиатурную навигацию', async () => {
    const labels = getMessages('ru').management
    await render(
        <ParticipantSessionContext.Provider value={session}>
            <TestQuerySnapshot
                queryKey={participantKeys.managementParticipants(
                    session.ownerUserId,
                    'organizer',
                    'ru',
                    '23',
                    7,
                    'expired',
                )}
                data={{
                    event: {
                        title: 'Митап',
                        warning: { occupiedSeats: 9, capacity: 4 },
                        availability: { availableSeats: 0 },
                    },
                    items: [],
                    pagination: { totalItems: 2, pageSize: 20 },
                }}
            >
                <ManagementParticipantsReader
                    scope="organizer"
                    locale="ru"
                    eventId="23"
                    page={7}
                    status="expired"
                    bitrixAdminUrl="https://bitrix.example/bitrix/admin/"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
    )
    const bitrix = page.getByRole('link', { name: labels.openBitrix })
    await expect.element(bitrix).toHaveAttribute('href', 'https://bitrix.example/bitrix/admin/')
    expect(page.getByText(labels.conflict, { exact: false }).element().textContent).toContain(
        `(9 / 4). ${labels.available}: 0`,
    )
    await expect
        .element(page.getByRole('link', { name: labels.first }))
        .toHaveAttribute('href', participantHref('organizer', 'ru', '23', 1, 'expired'))
    bitrix.element().focus()
    await userEvent.tab()
    await expect.element(page.getByRole('link', { name: labels.statuses.confirmed })).toHaveFocus()
})

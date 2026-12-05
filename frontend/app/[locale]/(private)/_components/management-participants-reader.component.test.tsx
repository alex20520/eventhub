import { zManagementParticipants } from '@repo/api/schemas'
import { QueryClient } from '@tanstack/react-query'
import { expect, it, vi } from 'vitest'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { participantHref, registrationCardHref } from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { nextNavigationMock } from '#/tests/mocks/next-navigation'
import { expectPaginationSpacing } from '#/tests/pagination-spacing'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'

import { ManagementParticipantsReader } from './management-participants-reader'

const session = testSession('organizer')
const event = {
    eventId: '23',
    title: 'Митап',
    startsAt: '2026-12-12T07:00:00Z',
    timezone: 'Europe/Moscow',
    capacity: 100,
    occupiedSeats: 9,
    availability: { availableSeats: 91 },
    features: { occupancySummaryAvailable: false },
}
const cases = ([403, 404, 503] as const).map((statusCode) => ({
    statusCode,
    context: {
        ...session,
        runProtected: vi.fn(async () => new Response(null, { status: statusCode })),
    },
}))

it.each([
    ['organizer', 'ru'],
    ['organizer', 'en'],
    ['admin', 'ru'],
    ['admin', 'en'],
] as const)(
    'повторяет ошибку чтения и убирает кнопку после успеха: %s %s',
    async (scope, locale) => {
        const labels = getMessages(locale).management
        const snapshot = {
            event: {
                ...event,
                endsAt: null,
                published: true,
                warning: null,
                availability: {
                    availableSeats: 91,
                    canRegister: true,
                    reason: null,
                    calculatedAt: '2026-12-01T10:00:00Z',
                },
            },
            items: [],
            pagination: { page: 1, pageSize: 20, totalItems: 0 },
            calculatedAt: '2026-12-01T10:00:00Z',
        }
        const fetch = vi
            .spyOn(globalThis, 'fetch')
            .mockResolvedValueOnce(new Response(null, { status: 503 }))
            .mockResolvedValueOnce(Response.json(snapshot))
        await render(
            <ParticipantSessionContext value={session}>
                <ManagementParticipantsReader {...{ scope, locale }} eventId="23" />
            </ParticipantSessionContext>,
            new QueryClient({ defaultOptions: { queries: { refetchOnWindowFocus: false } } }),
        )
        await expect.element(page.getByRole('alert')).toHaveTextContent(labels.participantsFailed)
        await page.getByRole('button', { name: labels.retry, exact: true }).click()
        await expect
            .element(page.getByText(labels.emptyParticipants, { exact: true }))
            .toBeVisible()
        await expect.element(page.getByRole('alert')).not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.retry, exact: true }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.refreshParticipants }))
            .not.toBeInTheDocument()
        expect(fetch).toHaveBeenCalledTimes(2)
    },
)

it.each([
    ['admin', 'en'],
    ['organizer', 'ru'],
] as const)(
    'передаёт множественный фильтр списку, пагинации и CSV, восстанавливает URL: %s %s',
    async (scope, locale) => {
        const labels = getMessages(locale).management
        const client = new QueryClient()
        const data = zManagementParticipants.parse({
            event: {
                ...event,
                endsAt: null,
                published: true,
                warning: null,
                availability: {
                    availableSeats: 91,
                    canRegister: true,
                    reason: null,
                    calculatedAt: '2026-12-01T10:00:00Z',
                },
            },
            items: [
                {
                    registrationId: '019b1000-0000-7000-8000-000000000003',
                    groupId: '019b1000-0000-7000-8000-000000000004',
                    eventId: '23',
                    participantName: 'Анна',
                    participantEmail: 'participant@example.test',
                    status: 'confirmed',
                    createdAt: '2026-01-01T10:00:00Z',
                    holdExpiresAt: null,
                    amountMinor: 0,
                    currency: null,
                    payment: [],
                    refund: [],
                    financial: null,
                    actions: { cancel: null },
                },
            ],
            pagination: { page: 1, pageSize: 20, totalItems: 42 },
            calculatedAt: '2026-12-01T10:00:00Z',
        })
        nextNavigationMock.searchParams = new URLSearchParams({ page: '2' })
        client.setQueryData(
            participantKeys.managementParticipants(
                session.ownerUserId,
                scope,
                locale,
                '23',
                2,
                'confirmed',
            ),
            data,
        )
        const pending = Promise.withResolvers<Response>()
        const fetch = vi
            .spyOn(globalThis, 'fetch')
            .mockImplementation(async (url) =>
                typeof url === 'string' && url.includes('/export?')
                    ? new Response(null, { status: 503 })
                    : pending.promise.then((response) => response.clone()),
            )
        const push = vi
            .spyOn(globalThis.history, 'pushState')
            .mockImplementation((_state, _unused, url) => {
                nextNavigationMock.searchParams = new URL(
                    String(url),
                    globalThis.location.origin,
                ).searchParams
            })
        const view = () => (
            <ParticipantSessionContext value={session}>
                <ManagementParticipantsReader {...{ scope, locale }} eventId="23" />
            </ParticipantSessionContext>
        )
        const rendered = await render(view(), client)
        await expectPaginationSpacing(
            page.getByRole('navigation', { name: labels.participantPagination }).element(),
        )
        const input = page.getByRole('combobox', { name: labels.statusLabel })
        const originalInput = input.element()
        await input.click()
        await page.getByRole('option', { name: labels.statuses.expired, exact: true }).click()
        const status = 'confirmed,expired'
        expect(push).toHaveBeenLastCalledWith(
            null,
            '',
            participantHref(scope, locale, '23', 1, status),
        )
        await rendered.rerender(view())
        await expect.element(input).toHaveAttribute('aria-expanded', 'true')
        expect(input.element()).toBe(originalInput)
        await vi.waitFor(() =>
            expect(fetch).toHaveBeenCalledWith(
                `/api/participant/management-events/23/participants?${new URLSearchParams({ scope, locale, page: '1', status })}`,
                expect.any(Object),
            ),
        )
        pending.resolve(Response.json(data))
        await expect
            .element(page.getByText('participant@example.test', { exact: false }))
            .toBeVisible()
        await userEvent.keyboard('{Escape}')
        await expect
            .element(page.getByRole('link', { name: labels.next, exact: true }))
            .toHaveAttribute('href', participantHref(scope, locale, '23', 2, status))

        const card = page
            .getByRole('link', { name: data.items[0]!.registrationId, exact: true })
            .query()
        expect(card?.getAttribute('href') ?? null).toBe(
            scope === 'admin'
                ? registrationCardHref(locale, data.items[0]!.registrationId, 1, status)
                : null,
        )

        await page.getByRole('button', { name: labels.exportOpen }).click()
        await page.getByRole('button', { name: labels.exportCsv, exact: true }).click()
        const csvInput = fetch.mock.calls.at(-1)?.[0]
        const csv = new URL(
            typeof csvInput === 'string' ? csvInput : '',
            globalThis.location.origin,
        )
        expect(csv.pathname).toContain('/participants/export')
        expect(csv.searchParams.get('status')).toBe(status)
        expect(csv.searchParams.has('page')).toBe(false)
        await userEvent.keyboard('{Escape}')
        nextNavigationMock.searchParams = new URLSearchParams({ page: '2' })
        await rendered.rerender(view())
        await expect
            .element(
                page.getByRole('button', {
                    name: labels.removeStatus.replace('{status}', labels.statuses.expired),
                }),
            )
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('link', { name: labels.next, exact: true }))
            .toHaveAttribute('href', participantHref(scope, locale, '23', 3, 'confirmed'))
    },
)

it('отказ CSV убирает страницы и фильтры события, останавливает старый GET и не затрагивает другую область', async () => {
    const labels = getMessages('ru').management
    const client = new QueryClient()
    const key = participantKeys.managementParticipants(
        session.ownerUserId,
        'organizer',
        'ru',
        '23',
        1,
        'confirmed',
    )
    const otherPage = participantKeys.managementParticipants(
        session.ownerUserId,
        'organizer',
        'en',
        '23',
        2,
        'all',
    )
    const otherScope = participantKeys.managementParticipants(
        session.ownerUserId,
        'admin',
        'ru',
        '23',
        1,
        'confirmed',
    )
    const otherOwner = participantKeys.managementParticipants(
        'other',
        'organizer',
        'ru',
        '23',
        1,
        'confirmed',
    )
    const data = zManagementParticipants.parse({
        event: {
            ...event,
            endsAt: null,
            published: true,
            warning: null,
            availability: {
                availableSeats: 91,
                canRegister: true,
                reason: null,
                calculatedAt: '2026-12-01T10:00:00Z',
            },
        },
        items: [
            {
                registrationId: '019b1000-0000-7000-8000-000000000003',
                groupId: '019b1000-0000-7000-8000-000000000004',
                eventId: '23',
                participantName: 'Анна',
                participantEmail: 'participant@example.test',
                status: 'confirmed',
                createdAt: '2026-01-01T10:00:00Z',
                holdExpiresAt: null,
                amountMinor: 0,
                currency: null,
                payment: [],
                refund: [],
                financial: null,
                actions: { cancel: null },
            },
        ],
        pagination: { page: 1, pageSize: 20, totalItems: 1 },
        calculatedAt: '2026-12-01T10:00:00Z',
    })

    for (const savedKey of [key, otherPage, otherScope, otherOwner]) {
        client.setQueryData(savedKey, data)
    }

    const old = Promise.withResolvers<Response>()
    const fetch = vi
        .spyOn(globalThis, 'fetch')
        .mockImplementation(async (url) =>
            typeof url === 'string' && url.includes('/export?')
                ? new Response(null, { status: 403 })
                : old.promise,
        )
    await render(
        <ParticipantSessionContext value={session}>
            <ManagementParticipantsReader scope="organizer" locale="ru" eventId="23" />
        </ParticipantSessionContext>,
        client,
    )
    void client.refetchQueries({ queryKey: key, exact: true })
    await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(1))
    await page.getByRole('button', { name: labels.exportOpen }).click()
    await page.getByRole('button', { name: labels.exportCsv, exact: true }).click()
    await expect.element(page.getByRole('alert')).toHaveTextContent(labels.forbidden)
    expect(fetch.mock.calls[0]?.[1]?.signal?.aborted).toBe(true)
    expect(client.getQueryData(otherPage)).toBe('forbidden')
    expect(client.getQueryData(otherScope)).toStrictEqual(data)
    expect(client.getQueryData(otherOwner)).toStrictEqual(data)
    old.resolve(Response.json(data))
    await expect
        .element(page.getByText('participant@example.test', { exact: false }))
        .not.toBeInTheDocument()
    expect(client.getQueryData(key)).toBe('forbidden')
})

it.each(cases)(
    'различает отказ и техническую ошибку при ответе $statusCode',
    async ({ context, statusCode }) => {
        const labels = getMessages('ru').management
        const client = new QueryClient()
        const queryKey = participantKeys.managementParticipants(
            session.ownerUserId,
            'organizer',
            'ru',
            '23',
            1,
            'confirmed',
        )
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
                        event,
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
                    <ManagementParticipantsReader scope="organizer" locale="ru" eventId="23" />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
            client,
        )
        const participant = page.getByText('participant@example.test', { exact: false })
        await expect.element(participant).toBeVisible()
        await expect
            .element(page.getByRole('button', { name: labels.refreshParticipants }))
            .not.toBeInTheDocument()
        await expect
            .element(page.getByRole('button', { name: labels.retry, exact: true }))
            .not.toBeInTheDocument()
        await client.refetchQueries({ queryKey, exact: true })
        const message = {
            403: labels.forbidden,
            404: labels.missingEvent,
            503: labels.participantsStale,
        }[statusCode]
        await expect.element(page.getByRole('alert')).toHaveTextContent(message)
        expect(participant.query() !== null).toBe(statusCode === 503)
        const retry = page.getByRole('button', { name: labels.retry, exact: true })

        expect(retry.elements()).toHaveLength(statusCode === 503 ? 1 : 0)

        for (const _button of retry.elements()) {
            const calls = context.runProtected.mock.calls.length
            await retry.click()
            await vi.waitFor(() => expect(context.runProtected).toHaveBeenCalledTimes(calls + 1))
            await expect.element(retry).toBeEnabled()
        }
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
        nextNavigationMock.searchParams = new URLSearchParams({ page: '2', status: 'all' })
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
                            event: { ...event, title: 'Event', timezone: zone },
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
            .element(page.getByRole('combobox', { name: labels.management.statusLabel }))
            .toHaveAttribute('placeholder', labels.management.all)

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

it.each([
    ['organizer', 'ru'],
    ['organizer', 'en'],
    ['admin', 'ru'],
    ['admin', 'en'],
] as const)(
    'показывает конфликт при пустой дальней странице и сохраняет клавиатурную навигацию: %s %s',
    async (scope, locale) => {
        nextNavigationMock.searchParams = new URLSearchParams({ page: '7', status: 'expired' })
        const labels = getMessages(locale).management
        await render(
            <ParticipantSessionContext.Provider value={session}>
                <TestQuerySnapshot
                    queryKey={participantKeys.managementParticipants(
                        session.ownerUserId,
                        scope,
                        locale,
                        '23',
                        7,
                        'expired',
                    )}
                    data={{
                        event: {
                            ...event,
                            capacity: 4,
                            warning: { occupiedSeats: 9, capacity: 4 },
                            availability: { availableSeats: 0 },
                        },
                        items: [],
                        pagination: { totalItems: 2, pageSize: 20 },
                    }}
                >
                    <ManagementParticipantsReader
                        scope={scope}
                        locale={locale}
                        eventId="23"
                        bitrixAdminUrl="https://bitrix.example/bitrix/admin/"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const bitrix = page.getByRole('link', { name: labels.openBitrix })
        await expect.element(bitrix).toHaveAttribute('href', 'https://bitrix.example/bitrix/admin/')
        await expect.element(bitrix).toHaveAttribute('target', '_blank')
        await expect.element(bitrix).toHaveAttribute('rel', 'noopener noreferrer')
        await expect.element(bitrix).toHaveAttribute('referrerpolicy', 'no-referrer')
        expect(page.getByText(labels.conflict, { exact: false }).element().textContent).toContain(
            `(9 / 4). ${labels.available}: 0`,
        )
        await expect
            .element(
                page.getByRole('link', {
                    name: getMessages(locale)
                        .cabinet.pagePosition.replace('{page}', '1')
                        .replace('{pages}', '1'),
                }),
            )
            .toHaveAttribute('href', participantHref(scope, locale, '23', 1, 'expired'))
        await expect
            .element(
                page.getByRole('link', {
                    name: getMessages(locale)
                        .cabinet.pagePosition.replace('{page}', '1')
                        .replace('{pages}', '1'),
                }),
            )
            .not.toHaveAttribute('target')
        bitrix.element().focus()
        await userEvent.tab()
        await expect.element(page.getByRole('button', { name: labels.exportOpen })).toHaveFocus()
        await userEvent.tab()
        await expect.element(page.getByRole('combobox', { name: labels.statusLabel })).toHaveFocus()
    },
)

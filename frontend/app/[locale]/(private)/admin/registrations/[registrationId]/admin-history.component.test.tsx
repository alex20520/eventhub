import type { RegistrationHistoryPage } from '@repo/api'

import { QueryClient } from '@tanstack/react-query'
import { expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { getHistoryMessages } from '#/modules/management/history-messages'
import { participantHref, registrationCardHref } from '#/modules/management/participant-query'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { expectPaginationSpacing } from '#/tests/pagination-spacing'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { RegistrationHistoryReader } from '@/[locale]/(private)/admin/registrations/[registrationId]/registration-history-reader'

const id = '019b1000-0000-7000-8000-000000000003'
const snapshot: RegistrationHistoryPage = {
    registration: {
        registrationId: id,
        groupId: '019b1000-0000-7000-8000-000000000004',
        eventId: 'event',
        isGroupAuthor: false,
        participant: { name: 'Participant', email: 'participant@example.test' },
        event: {
            title: 'EventHub Conf 2026',
            url: '/event',
            startsAt: '2026-12-12T07:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
            published: true,
            lastReschedule: null,
        },
        status: 'cancelled',
        createdAt: '2026-11-18T11:32:00Z',
        holdExpiresAt: null,
        amountMinor: '9007199254740993',
        currency: 'RUB',
        cancellation: null,
        financial: null,
        payment: [
            {
                paymentId: '019b1000-0000-7000-8000-000000000009',
                amountMinor: 490_000,
                currency: 'RUB',
                status: 'failed',
                capturedAt: null,
                accountedAt: null,
                signedSuccessReceivedAt: null,
                reviewStatus: 'not_required',
            },
            {
                paymentId: '019b1000-0000-7000-8000-000000000010',
                amountMinor: 490_000,
                currency: 'RUB',
                status: 'succeeded',
                capturedAt: '2026-11-18T11:33:08Z',
                accountedAt: '2026-11-18T11:35:10Z',
                signedSuccessReceivedAt: '2026-11-18T11:35:09Z',
                reviewStatus: 'not_required',
            },
        ],
        refund: [
            {
                refundId: '019b1000-0000-7000-8000-000000000020',
                paymentId: '019b1000-0000-7000-8000-000000000010',
                status: 'reserved',
                reason: 'cancelled_share',
                amountMinor: 490_000,
                currency: 'RUB',
            },
        ],
        actions: {
            pay: null,
            cancel: {
                allowed: false,
                reason: 'cancelled',
                cutoffAt: '2026-12-12T06:45:00Z',
                financialConsequence: null,
            },
        },
    },
    pagination: { page: 1, totalItems: 42, pageSize: 20 },
    timeline: [
        {
            kind: 'payment',
            historyId: 'payment:z',
            occurredAt: '2026-11-18T11:35:10Z',
            operationId: 'original-payment',
            fromStatus: 'pending',
            toStatus: 'succeeded',
            actorId: null,
            capturedAt: '2026-11-18T11:33:08Z',
            receivedAt: '2026-11-18T11:35:09Z',
            amountMinor: '490000',
            reason: null,
        },
        {
            kind: 'registration',
            historyId: 'registration:a',
            occurredAt: '2026-11-18T11:35:10Z',
            operationId: 'original-registration',
            fromStatus: 'pending_payment',
            toStatus: 'confirmed',
            actorId: 'original-actor',
            capturedAt: null,
            receivedAt: null,
            amountMinor: null,
            reason: null,
        },
        {
            kind: 'registration',
            historyId: 'registration:creation',
            occurredAt: '2026-11-18T11:35:10Z',
            operationId: 'original-creation',
            fromStatus: null,
            toStatus: 'pending_payment',
            actorId: 'original-creator',
            capturedAt: null,
            receivedAt: null,
            amountMinor: null,
            reason: null,
        },
    ],
}

function expectRecordTypography(details: Element, history: Element, width: number) {
    for (const element of [
        ...details.querySelectorAll('dt, dd, p, h4, span'),
        ...history.querySelectorAll('time, span, p'),
        ...document.querySelectorAll('[data-slot="badge"]'),
    ]) {
        const style = getComputedStyle(element)
        expect(style.fontSize).toBe('14px')
        expect(style.lineHeight).toBe('20px')
        expect(style.fontFamily).toContain(
            element.matches('[data-typography-preset="technical-value"]') ? 'mono' : 'Manrope',
        )
    }

    for (const element of details.querySelectorAll('dt, h4')) {
        expect(getComputedStyle(element).fontWeight).toBe('700')
    }

    for (const element of details.querySelectorAll('dd')) {
        expect(getComputedStyle(element).fontWeight).toBe('400')
    }

    for (const element of [details, history]) {
        expect(getComputedStyle(element.querySelector('h2')!).fontSize).toBe(
            width < 768 ? '20px' : '22px',
        )
        expect(element.scrollWidth).toBeLessThanOrEqual(element.clientWidth)
        const content = element.querySelector('[data-slot="card-content"]')!
        expect(getComputedStyle(content).paddingLeft).toBe('24px')
        expect(getComputedStyle(content).rowGap).toBe('24px')
    }
}

it.each([
    { currentPage: 1, totalItems: 3 },
    { currentPage: 3, totalItems: 42 },
])(
    'не оставляет пустую строку действий в конце истории: $currentPage',
    async ({ currentPage, totalItems }) => {
        const session = testSession('admin-reader')
        const text = getHistoryMessages('en')
        await render(
            <ParticipantSessionContext.Provider value={session}>
                <TestQuerySnapshot
                    queryKey={participantKeys.registrationHistory(
                        session.ownerUserId,
                        'en',
                        id,
                        currentPage,
                    )}
                    data={{
                        ...snapshot,
                        pagination: { ...snapshot.pagination, page: currentPage, totalItems },
                    }}
                >
                    <RegistrationHistoryReader
                        locale="en"
                        registrationId={id}
                        page={currentPage}
                        listPage={1}
                        status=""
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        const history = page.getByRole('region', { name: text.history })
        const counter = history.getByRole('status').element()
        expect(counter.parentElement!.lastElementChild).toBe(counter)

        if (totalItems > 20) {
            await expectPaginationSpacing(
                history.getByRole('navigation', { name: text.pagination }).element(),
            )

            return
        }

        await expect.element(history.getByRole('navigation')).not.toBeInTheDocument()

        for (const width of [390, 768]) {
            await page.viewport(width, 900)
            expect(counter.parentElement!.parentElement!.getBoundingClientRect().bottom).toBe(
                counter.getBoundingClientRect().bottom,
            )
        }
    },
)

it.each([
    ['ru', 'light'],
    ['ru', 'dark'],
    ['en', 'light'],
    ['en', 'dark'],
] as const)(
    'd03: текущие состояния и серверная история, обе ширины: %s %s',
    async (locale, theme) => {
        const session = testSession('admin-reader')
        const text = getHistoryMessages(locale)
        const labels = getMessages(locale)
        const data = {
            ...snapshot,
            registration: {
                ...snapshot.registration,
                event: {
                    ...snapshot.registration.event,
                    title: 'EventHubConference'.repeat(20),
                },
                participant: {
                    name: 'Participant'.repeat(12),
                    email: `${'long'.repeat(22)}@example.test`,
                },
            },
            timeline: snapshot.timeline.map((fact) => ({
                ...fact,
                operationId: fact.operationId.repeat(15),
            })),
        }
        await render(
            <main data-theme={theme} className="mx-auto max-w-7xl p-4">
                <ParticipantSessionContext.Provider value={session}>
                    <TestQuerySnapshot
                        queryKey={participantKeys.registrationHistory(
                            session.ownerUserId,
                            locale,
                            id,
                            1,
                        )}
                        data={data}
                    >
                        <RegistrationHistoryReader
                            locale={locale}
                            registrationId={id}
                            page={1}
                            listPage={4}
                            status="pending_payment,cancelled"
                        />
                    </TestQuerySnapshot>
                </ParticipantSessionContext.Provider>
            </main>,
        )
        const history = page.getByRole('region', { name: text.history })
        await expectPaginationSpacing(
            history.getByRole('navigation', { name: text.pagination }).element(),
        )
        expect(
            page
                .getByRole('button', {
                    name: /Обновить карточку|Refresh registration|Refresh card/,
                })
                .query(),
        ).toBeNull()
        expect(page.getByRole('button', { name: labels.cabinet.retryRead }).query()).toBeNull()
        const facts = history.element().querySelectorAll('li')
        expect(facts[0]?.textContent).toContain('original-payment')
        expect(facts[0]?.textContent).toContain(text.system)
        expect(facts[0]?.textContent).toContain(text.capture)
        expect(facts[0]?.textContent).toContain(text.received)
        expect(facts[0]?.textContent).toContain(
            new Intl.DateTimeFormat(locale, {
                dateStyle: 'medium',
                timeStyle: 'medium',
                timeZone: 'Europe/Moscow',
            }).format(new Date('2026-11-18T11:33:08Z')),
        )
        expect(facts[0]?.textContent).toContain(
            new Intl.DateTimeFormat(locale, {
                dateStyle: 'medium',
                timeStyle: 'medium',
                timeZone: 'Europe/Moscow',
            }).format(new Date('2026-11-18T11:35:09Z')),
        )
        expect(facts[1]?.textContent).toContain('original-actor')
        expect(history.element().textContent).not.toContain('admin-reader')
        await expect
            .element(page.getByRole('region', { name: labels.management.statusLabel }))
            .toHaveTextContent(labels.management.statuses.cancelled)
        const money = page.getByRole('region', { name: text.money })
        await expect
            .element(
                page.getByRole('region', {
                    name: `${labels.management.payment} ${snapshot.registration.payment!.at(-1)!.paymentId}`,
                }),
            )
            .toHaveTextContent(labels.management.paymentStates.succeeded)
        await expect
            .element(
                page.getByRole('region', {
                    name: `${labels.management.refund} ${snapshot.registration.refund![0]!.refundId}`,
                }),
            )
            .toHaveTextContent(labels.cabinet.cancellationResult.refundStatuses.reserved)
        await expect
            .element(
                page.getByText(locale === 'ru' ? 'Кто создал запись' : 'Created by', {
                    exact: true,
                }),
            )
            .toBeVisible()
        expect(page.getByRole('region', { name: text.details }).element().textContent).toContain(
            'original-creator',
        )
        expect(page.getByRole('region', {
            name: `${labels.management.payment} ${snapshot.registration.payment![0]!.paymentId}`,
        }).query()).toBeNull()
        expect(money.element().textContent).toContain(labels.management.paymentStates.failed)
        expect(money.element().textContent).toContain(labels.management.paymentStates.succeeded)
        expect(money.element().textContent).toContain(
            labels.cabinet.cancellationResult.refundStatuses.reserved,
        )
        expect(
            page
                .getByRole('region', { name: text.details })
                .element()
                .textContent?.replaceAll(/\D/g, ''),
        ).toContain('9007199254740993')
        await expect
            .element(
                page
                    .getByRole('navigation', { name: labels.event.breadcrumb })
                    .getByRole('link', { name: labels.management.participants, exact: true }),
            )
            .toHaveAttribute(
                'href',
                participantHref('admin', locale, 'event', 4, 'pending_payment,cancelled'),
            )
        await expect
            .element(page.getByRole('link', { name: text.latest }))
            .toHaveAttribute(
                'href',
                registrationCardHref(locale, id, 4, 'pending_payment,cancelled', 3),
            )

        try {
            for (const width of [320, 390, 768, 1440, 1920]) {
                await page.viewport(width, 1000)
                await expect.element(history).toBeVisible()
                expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(window.innerWidth)
                const detailsBox = page
                    .getByRole('region', { name: text.details })
                    .element()
                    .getBoundingClientRect()
                const historyBox = history.element().getBoundingClientRect()
                const details = page.getByRole('region', { name: text.details }).element()

                expectRecordTypography(details, history.element(), width)
                expect(
                    width >= 1440
                        ? historyBox.left > detailsBox.right
                        : historyBox.top > detailsBox.top,
                ).toBe(true)
            }
        } finally {
            await page.viewport(1280, 720)
        }
    },
)

const failedSessions = [403, 404, 503].map((statusCode) => ({
    statusCode,
    session: {
        ...testSession('organizer'),
        runProtected: vi.fn(async () => new Response(null, { status: statusCode })),
    },
}))

it.each(failedSessions)(
    'защищённое чтение $statusCode убирает закрытые данные либо помечает устаревшие',
    async ({ session, statusCode }) => {
        const text = getHistoryMessages('ru')
        const labels = getMessages('ru')
        await render(
            <ParticipantSessionContext.Provider value={session}>
                <TestQuerySnapshot
                    queryKey={participantKeys.registrationHistory(session.ownerUserId, 'ru', id, 1)}
                    data={snapshot}
                >
                    <RegistrationHistoryReader
                        locale="ru"
                        registrationId={id}
                        page={1}
                        listPage={1}
                        status="confirmed"
                    />
                </TestQuerySnapshot>
            </ParticipantSessionContext.Provider>,
        )
        globalThis.dispatchEvent(new Event('blur'))
        globalThis.dispatchEvent(new Event('focus'))
        const expectedMessage =
            new Map([
                [403, labels.management.forbidden],
                [404, labels.cabinet.unavailable],
            ]).get(statusCode) ?? text.stale
        await expect.element(page.getByRole('alert')).toHaveTextContent(expectedMessage)
        expect(page.getByText('participant@example.test', { exact: false }).query() !== null).toBe(
            statusCode === 503,
        )
        expect(session.runProtected).toHaveBeenCalledWith('organizer', expect.any(Function), {
            waitForIdle: true,
        })
        const retry = page.getByRole('button', { name: labels.cabinet.retryRead })

        expect(retry.query() !== null).toBe(statusCode === 503)

        if (statusCode !== 503) {
            return
        }

        await expect.element(retry).toBeVisible()
        session.runProtected.mockResolvedValueOnce(Response.json(snapshot))
        await retry.click()
        await expect.element(page.getByRole('alert')).not.toBeInTheDocument()
        expect(retry.query()).toBeNull()
        expect(session.runProtected).toHaveBeenCalledTimes(2)
    },
)

it('показывает пустую дальнюю страницу и сохраняет контекст всех переходов', async () => {
    const session = testSession('admin')
    const text = getHistoryMessages('en')
    const data = {
        ...snapshot,
        pagination: { page: 9, pageSize: 20, totalItems: 21 },
        timeline: [],
    }
    await render(
        <ParticipantSessionContext.Provider value={session}>
            <TestQuerySnapshot
                queryKey={participantKeys.registrationHistory(session.ownerUserId, 'en', id, 9)}
                data={data}
            >
                <RegistrationHistoryReader
                    locale="en"
                    registrationId={id}
                    page={9}
                    listPage={7}
                    status="all"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
    )
    await expect.element(page.getByText(text.empty)).toBeVisible()
    await expect
        .element(page.getByRole('link', { name: text.creationFact }))
        .toHaveAttribute('href', registrationCardHref('en', id, 7, 'all'))
    await expect.element(page.getByRole('status')).toHaveTextContent('Loaded facts 0–0 of 21')
    await expect
        .element(page.getByRole('link', { name: getMessages('en').management.first }))
        .toHaveAttribute('href', registrationCardHref('en', id, 7, 'all'))
    await expect
        .element(page.getByRole('link', { name: text.latest }))
        .toHaveAttribute('href', registrationCardHref('en', id, 7, 'all', 2))
})

it('возврат фокуса обновляет последнюю страницу без постоянной кнопки обновления', async () => {
    const session = testSession('admin')
    const client = new QueryClient()
    const text = getHistoryMessages('en')
    const data = {
        ...snapshot,
        pagination: { page: 2, pageSize: 20, totalItems: 21 },
        timeline: snapshot.timeline.slice(0, 1),
    }
    const next = {
        ...data,
        pagination: { ...data.pagination, totalItems: 22 },
        timeline: [
            ...data.timeline,
            { ...snapshot.timeline[1]!, historyId: 'registration:new', operationId: 'new-fact' },
        ],
    }
    const expanded = {
        ...next,
        pagination: { ...next.pagination, totalItems: 41 },
        timeline: Array.from({ length: 20 }, (_, index) => ({
            ...next.timeline[1]!,
            historyId: `registration:new-${index}`,
        })),
    }
    const fetch = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValueOnce(Response.json(next))
        .mockResolvedValueOnce(Response.json(expanded))
    await render(
        <ParticipantSessionContext.Provider value={session}>
            <TestQuerySnapshot
                queryKey={participantKeys.registrationHistory(session.ownerUserId, 'en', id, 2)}
                data={data}
            >
                <RegistrationHistoryReader
                    locale="en"
                    registrationId={id}
                    page={2}
                    listPage={2}
                    status="expired"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
        client,
    )
    expect(
        page
            .getByRole('button', { name: /Обновить карточку|Refresh registration|Refresh card/ })
            .query(),
    ).toBeNull()
    expect(
        page.getByRole('button', { name: getMessages('en').cabinet.retryRead }).query(),
    ).toBeNull()
    globalThis.dispatchEvent(new Event('blur'))
    globalThis.dispatchEvent(new Event('focus'))
    await expect
        .poll(() => page.getByRole('region', { name: text.history }).element().textContent)
        .toContain('new-fact')
    await expect.element(page.getByRole('status')).toHaveTextContent('Loaded facts 21–22 of 22')
    globalThis.dispatchEvent(new Event('blur'))
    globalThis.dispatchEvent(new Event('focus'))
    await expect.element(page.getByRole('status')).toHaveTextContent('Loaded facts 21–40 of 41')
    await expect
        .element(page.getByRole('link', { name: text.latest }))
        .toHaveAttribute('href', registrationCardHref('en', id, 2, 'expired', 3))
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(fetch.mock.calls[0]?.[0]).toBe(
        `/api/participant/management-registrations/${id}/history?locale=en&page=2`,
    )
    expect(fetch.mock.calls[0]?.[1]).toMatchObject({
        method: 'GET',
        cache: 'no-store',
        headers: { 'x-participant-owner-id': 'admin' },
    })
})

it('опрос обновляет деньги и историю карточки, после окончательного результата чтение доступно при фокусе', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] })
    const session = testSession('admin')
    const text = getHistoryMessages('en')
    const final: RegistrationHistoryPage = {
        ...snapshot,
        registration: {
            ...snapshot.registration,
            refund: snapshot.registration.refund!.map((refund) => ({
                ...refund,
                status: 'succeeded',
            })),
        },
        timeline: [
            { ...snapshot.timeline[0]!, historyId: 'refund:final', operationId: 'final-refund' },
        ],
    }
    const request = vi
        .spyOn(globalThis, 'fetch')
        .mockImplementation(async () => Response.json(final))
    const screen = await render(
        <ParticipantSessionContext.Provider value={session}>
            <TestQuerySnapshot
                queryKey={participantKeys.registrationHistory(session.ownerUserId, 'en', id, 1)}
                data={snapshot}
            >
                <RegistrationHistoryReader
                    locale="en"
                    registrationId={id}
                    page={1}
                    listPage={1}
                    status="all"
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext.Provider>,
    )

    try {
        await vi.advanceTimersByTimeAsync(2999)
        expect(request).not.toHaveBeenCalled()
        await vi.advanceTimersByTimeAsync(1)
        await expect
            .element(page.getByRole('region', { name: text.history }))
            .toMatchTextContent('final-refund')
        await expect
            .element(page.getByRole('region', { name: text.money }))
            .toMatchTextContent(
                getMessages('en').cabinet.cancellationResult.refundStatuses.succeeded,
            )
        await vi.advanceTimersByTimeAsync(90_000)
        expect(request).toHaveBeenCalledTimes(1)
        expect(
            page
                .getByRole('button', {
                    name: /Обновить карточку|Refresh registration|Refresh card/,
                })
                .query(),
        ).toBeNull()
        globalThis.dispatchEvent(new Event('blur'))
        globalThis.dispatchEvent(new Event('focus'))
        await expect.poll(() => request.mock.calls.length).toBe(2)
        expect(
            request.mock.calls.every(
                ([path, init]) =>
                    path ===
                        `/api/participant/management-registrations/${id}/history?locale=en&page=1` &&
                    init?.method === 'GET',
            ),
        ).toBe(true)
    } finally {
        await screen.unmount()
        vi.useRealTimers()
    }
})

it('организатор по прямому ID получает отказ без личного чтения или смены роли', async () => {
    const session = testSession('organizer')
    const fetch = vi
        .spyOn(globalThis, 'fetch')
        .mockResolvedValue(new Response(null, { status: 403 }))
    await render(
        <ParticipantSessionContext.Provider value={session}>
            <RegistrationHistoryReader
                locale="en"
                registrationId={id}
                page={1}
                listPage={1}
                status="confirmed"
            />
        </ParticipantSessionContext.Provider>,
    )
    await expect
        .element(page.getByRole('alert'))
        .toHaveTextContent(getMessages('en').management.forbidden)
    expect(page.getByRole('region', { name: getHistoryMessages('en').history }).query()).toBeNull()
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(fetch.mock.calls[0]?.[0]).toBe(
        `/api/participant/management-registrations/${id}/history?locale=en&page=1`,
    )
})

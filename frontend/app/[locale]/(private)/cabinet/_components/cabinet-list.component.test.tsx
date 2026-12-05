import type { CabinetEventsResponse, MyRegistrationItem } from '@repo/api'

import { zCabinetEventsResponse } from '@repo/api/schemas'
import { Suspense, use } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { page as browserPage, userEvent } from 'vitest/browser'

import { LocaleToggle } from '#/components/eventhub/locale-toggle'
import { setLocale } from '#/i18n/actions'
import { getMessages } from '#/i18n/messages'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { nextNavigationMock, nextRouterMock } from '#/tests/mocks/next-navigation'
import { expectPaginationSpacing } from '#/tests/pagination-spacing'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'
import { CabinetListHeader } from '@/[locale]/(private)/cabinet/_components/cabinet-list-header'
import { CabinetListReader } from '@/[locale]/(private)/cabinet/_components/cabinet-list-reader'
import { CabinetListSkeleton } from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'
import { CabinetSessionBoundary } from '@/[locale]/(private)/cabinet/_components/cabinet-session-boundary'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const groupId = '019b1000-0000-7000-8000-000000000004'

vi.mock('#/i18n/actions', () => ({ setLocale: vi.fn() }))

// Сценарии области доступа повторяют MyRegistrationsApiTest::testAccessScopeAndPrivacy.
function seat(id: number, overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return {
        registrationId: `019b1000-0000-7000-8000-${String(id).padStart(12, '0')}`,
        groupId,
        eventId: 'cabinet-event',
        isGroupAuthor: false,
        participant: { name: `Участник ${id}`, email: `participant-${id}@example.org` },
        event: {
            title: 'Событие кабинета',
            url: '/api/v1/ru/events/cabinet-event',
            startsAt: '2099-12-10T12:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
            published: true,
            lastReschedule: null,
        },
        status: 'confirmed',
        createdAt: '2026-12-01T10:00:00Z',
        holdExpiresAt: null,
        amountMinor: 0,
        currency: null,
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            cancel: {
                allowed: true,
                reason: null,
                cutoffAt: '2099-12-10T11:45:00Z',
                financialConsequence: {
                    status: 'not_required',
                    reason: 'free_seat',
                    amountMinor: 0,
                    currency: null,
                },
            },
            pay: null,
        },
        ...overrides,
    }
}

function response(
    items: MyRegistrationItem[],
    pagination?: CabinetEventsResponse['pagination'],
): CabinetEventsResponse {
    return zCabinetEventsResponse.parse({
        items,
        groups: {},
        counts: { current: items.length, past: 0, cancelled: 0 },
        profile: { email: 'participant@example.org', name: null },
        pagination: pagination ?? { page: 1, pageSize: 20, totalItems: items.length },
    })
}

function verifiedList(data: CabinetEventsResponse) {
    return (
        <CabinetSessionBoundary
            snapshotId="list-snapshot"
            expectedOwnerUserId={ownerUserId}
            labels={getMessages('ru').auth}
            returnPath="/ru/cabinet"
        >
            <CabinetList data={data} locale="ru" period="current" />
        </CabinetSessionBoundary>
    )
}

beforeEach(() => {
    sessionStorage.clear()
})

function SuspendedList({ read }: { read: Promise<CabinetEventsResponse> }) {
    return <CabinetList data={use(read)} locale="ru" period="current" />
}

function interactiveList({
    data,
    locale = 'ru',
    owner = ownerUserId,
    page = 1,
    period = 'current',
}: {
    data?: CabinetEventsResponse
    locale?: 'en' | 'ru'
    owner?: string
    page?: number
    period?: 'current' | 'past'
}) {
    return (
        <ParticipantSessionContext value={testSession(owner)}>
            <TestQuerySnapshot
                queryKey={participantKeys.list(owner, locale, period, page)}
                data={data}
            >
                <CabinetListReader locale={locale} page={page} period={period} />
            </TestQuerySnapshot>
        </ParticipantSessionContext>
    )
}

describe('Состояния чтения списка', () => {
    it('обновляет ожидающее оплаты место до подтверждения без возврата фокуса', async () => {
        const original = seat(1, { status: 'pending_payment' })
        const waiting = response([original])
        const paid = response([seat(1)])
        const request = vi.mocked(fetch)
            .mockResolvedValueOnce(Response.json(waiting))
            .mockResolvedValueOnce(Response.json(paid))
        const screen = await render(interactiveList({ data: waiting }))
        await expect.element(screen.getByText('Ожидает оплаты', { exact: true })).toBeVisible()
        await expect
            .element(screen.getByText('Место подтверждено', { exact: true }), { timeout: 8000 })
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(2)
    }, 10000)

    it('при возврате фокуса сохраняет карточку до ответа и применяет свежие данные', async () => {
        const original = seat(1)
        const pending = Promise.withResolvers<Response>()
        const request = vi.mocked(fetch).mockReturnValueOnce(pending.promise)
        const screen = await render(interactiveList({ data: response([original]) }))
        const card = screen.getByText(original.event.title)
        const element = card.element()
        expect(request).not.toHaveBeenCalled()
        globalThis.dispatchEvent(new Event('focus'))
        await expect.poll(() => request.mock.calls.length).toBe(1)
        expect(card.element()).toBe(element)
        pending.resolve(
            Response.json(
                response([
                    {
                        ...original,
                        event: { ...original.event, title: 'Новое название' },
                    },
                ]),
            ),
        )
        await expect.element(screen.getByText('Новое название')).toBeVisible()
    })

    it('показывает нейтральный Suspense-скелетон до результата без пустого раздела', async () => {
        const labels = getMessages('ru').cabinet
        let finish: (data: CabinetEventsResponse) => void = () => undefined
        const read = new Promise<CabinetEventsResponse>((resolve) => {
            finish = resolve
        })
        const screen = await render(
            <Suspense fallback={<CabinetListSkeleton locale="ru" />}>
                <SuspendedList read={read} />
            </Suspense>,
        )

        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.loading)
        await expect.element(screen.getByRole('status')).toHaveAttribute('aria-busy', 'true')
        await expect.element(screen.getByText(labels.emptyCurrentTitle)).not.toBeInTheDocument()
        await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
        finish(response([]))
        await expect
            .element(screen.getByRole('heading', { name: labels.emptyCurrentTitle }))
            .toBeVisible()
        await expect.element(screen.getByRole('status')).not.toBeInTheDocument()
    })

    it.each([
        ['ru', 'current'],
        ['ru', 'past'],
        ['en', 'current'],
        ['en', 'past'],
    ] as const)(
        'объясняет пустой раздел %s/%s и показывает переключатель разделов',
        async (locale, period) => {
            const labels = getMessages(locale).cabinet
            const current = period === 'current'
            const screen = await render(
                <CabinetList data={response([])} locale={locale} period={period} />,
            )

            await expect
                .element(
                    screen.getByText(
                        current ? labels.emptyCurrentDescription : labels.emptyPastDescription,
                    ),
                )
                .toBeVisible()
            await expect
                .element(
                    screen.getByRole('tab', {
                        name: current ? labels.periods.current : labels.periods.past,
                        exact: false,
                    }),
                )
                .toHaveAttribute('aria-selected', 'true')
            await screen
                .getByRole('tab', {
                    name: current ? labels.periods.past : labels.periods.current,
                    exact: false,
                })
                .click()
            expect(nextRouterMock.push).toHaveBeenCalledWith(
                `/${locale}/cabinet?period=${current ? 'past' : 'current'}`,
                { scroll: false },
            )
            await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it.each(['ru', 'en'] as const)(
        'отличает первую ошибку от пустоты и повторяет только GET: %s',
        async (locale) => {
            const labels = getMessages(locale).cabinet
            const firstRead = Promise.withResolvers<Response>()
            vi.mocked(fetch).mockReturnValueOnce(firstRead.promise)
            const screen = await render(interactiveList({ locale, period: 'past', page: 2 }))

            await expect.element(screen.getByText(labels.loading, { exact: true })).toBeVisible()
            expect(screen.getByRole('alert').elements()).toHaveLength(0)
            expect(screen.getByRole('button', { name: labels.retryRead }).elements()).toHaveLength(
                0,
            )
            firstRead.resolve(new Response(null, { status: 503 }))
            await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
            await expect.element(screen.getByText(labels.emptyPastTitle)).not.toBeInTheDocument()
            let finish: (result: Response) => void = () => undefined
            vi.mocked(fetch).mockReturnValueOnce(
                new Promise((resolve) => {
                    finish = resolve
                }),
            )
            await screen.getByRole('button', { name: labels.retryRead }).click()
            await expect
                .element(screen.getByRole('button', { name: labels.refreshing }))
                .toBeDisabled()
            finish(Response.json(response([seat(3)])))

            await expect
                .element(screen.getByText(seat(3).participant.email, { exact: false }))
                .toBeVisible()
            await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
            expect(fetch).toHaveBeenCalledTimes(2)

            for (const [url, init] of vi.mocked(fetch).mock.calls) {
                expect(url).toBe(
                    `/api/participant/cabinet-events?locale=${locale}&period=past&page=2`,
                )
                expect(init?.signal).toBeInstanceOf(AbortSignal)
                expect(init).toStrictEqual({
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'x-participant-owner-id': ownerUserId },
                    signal: init?.signal,
                })
            }
        },
    )

    it.each(['network', '5xx', 'malformed'])(
        'позволяет повторить чтение после %s и скрывает кнопку при успехе',
        async (failure) => {
            const labels = getMessages('ru').cabinet
            const own = seat(3)
            const read = Promise.withResolvers<Response>()
            vi.mocked(fetch).mockReturnValueOnce(read.promise)
            const screen = await render(interactiveList({}))
            expect(fetch).toHaveBeenCalledTimes(1)

            if (failure === 'network') {
                read.reject(new TypeError('network'))
            } else {
                read.resolve(
                    failure === '5xx'
                        ? new Response(null, { status: 503 })
                        : Response.json({ items: [], pagination: { totalItems: 0 } }),
                )
            }

            await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
            await expect
                .element(screen.getByText(own.participant.email, { exact: false }))
                .not.toBeInTheDocument()
            await expect.element(screen.getByText(labels.emptyCurrentTitle)).not.toBeInTheDocument()

            await expect
                .element(screen.getByRole('button', { name: labels.retryRead }))
                .toBeEnabled()
            vi.mocked(fetch).mockResolvedValueOnce(Response.json(response([])))
            await screen.getByRole('button', { name: labels.retryRead }).click()
            await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
            await expect
                .element(screen.getByText(own.participant.email, { exact: false }))
                .not.toBeInTheDocument()
            await expect
                .element(screen.getByRole('heading', { name: labels.emptyCurrentTitle }))
                .toBeVisible()
            await expect.element(screen.getByRole('button')).not.toBeInTheDocument()
            expect(fetch).toHaveBeenCalledTimes(2)

            for (const [, init] of vi.mocked(fetch).mock.calls) {
                expect(init?.method).toBe('GET')
            }
        },
    )

    it.each([
        { owner: groupId },
        { locale: 'en' as const },
        { period: 'past' as const },
        { page: 2 },
    ])(
        'не переносит старые данные в другой контекст %j и отбрасывает запоздалый GET',
        async (context) => {
            const own = seat(3)
            const oldRead = Promise.withResolvers<Response>()
            vi.mocked(fetch)
                .mockReturnValueOnce(oldRead.promise)
                .mockResolvedValueOnce(Response.json(response([seat(7)])))
                .mockResolvedValueOnce(Response.json(response([])))
            const screen = await render(interactiveList({}))
            await expect.poll(() => vi.mocked(fetch).mock.calls.length).toBe(1)
            const signal = vi.mocked(fetch).mock.calls[0]?.[1]?.signal
            await screen.rerender(interactiveList(context))
            await expect
                .element(screen.getByText(seat(7).participant.email, { exact: false }))
                .toBeVisible()
            expect(signal?.aborted).toBe(true)
            oldRead.resolve(Response.json(response([own])))
            await screen.rerender(interactiveList({}))
            await expect
                .element(
                    screen.getByRole('heading', {
                        name: getMessages('ru').cabinet.emptyCurrentTitle,
                    }),
                )
                .toBeVisible()
            await expect
                .element(screen.getByText(own.participant.email, { exact: false }))
                .not.toBeInTheDocument()
            expect(fetch).toHaveBeenCalledTimes(3)
        },
    )

    it('убирает прежнюю выдачу при 401 повторного GET через общую границу сессии', async () => {
        const labels = getMessages('ru')
        const own = seat(3)
        vi.mocked(fetch).mockImplementation(async (input) =>
            input === '/api/participant/session'
                ? Response.json({ user: { id: ownerUserId, email: 'participant@example.org' } })
                : new Response(null, { status: 401 }),
        )
        const screen = await render(
            <CabinetSessionBoundary
                snapshotId="reader-session"
                expectedOwnerUserId={ownerUserId}
                labels={labels.auth}
                returnPath="/ru/cabinet"
            >
                <TestQuerySnapshot
                    queryKey={participantKeys.list(ownerUserId, 'ru', 'current', 1)}
                    data={response([own])}
                >
                    <CabinetListReader locale="ru" period="current" page={1} />
                </TestQuerySnapshot>
            </CabinetSessionBoundary>,
        )

        await expect
            .element(screen.getByText(own.participant.email, { exact: false }))
            .toBeVisible()
        globalThis.dispatchEvent(new Event('focus'))
        await expect.element(screen.getByText(labels.auth.sessionExpired)).toBeVisible()
        await expect
            .element(screen.getByText(own.participant.email, { exact: false }))
            .not.toBeInTheDocument()
        await expect.element(screen.getByText(labels.cabinet.refreshFailed)).not.toBeInTheDocument()
    })
})

afterEach(() => {
    sessionStorage.clear()
    document.documentElement.removeAttribute('data-theme')
})

describe('Список в теме v3', () => {
    it.each([
        ['ru', 'light'],
        ['ru', 'dark'],
        ['en', 'light'],
        ['en', 'dark'],
    ] as const)('сохраняет длинные значения и доступные действия: %s/%s', async (locale, theme) => {
        document.documentElement.dataset.theme = theme
        const labels = getMessages(locale)
        const title = 'ДлинноеНазваниеМероприятия'.repeat(8)
        const name = 'ОченьДлинноеИмяУчастника'.repeat(6)
        const own = seat(3, {
            participant: { name, email: `${'participant'.repeat(15)}@example.test` },
        })
        const data = response(
            [
                {
                    ...own,
                    event: {
                        ...own.event,
                        title,
                        startsAt: '2099-12-10T23:30:00Z',
                        timezone: 'Asia/Vladivostok',
                    },
                },
            ],
            { page: 2, pageSize: 20, totalItems: 45 },
        )
        const screen = await render(
            <main className="eventhub-container grid gap-6">
                <CabinetListHeader locale={locale} />
                <CabinetList data={data} locale={locale} period="past" />
            </main>,
        )

        try {
            for (const width of [320, 390, 768, 1440, 1920]) {
                await browserPage.viewport(width, 900)
                await expect.element(screen.getByRole('heading', { name: title })).toBeVisible()
                await expect.element(screen.getByText(name, { exact: false })).toBeVisible()
                await expect
                    .element(screen.getByText(labels.status.states.placeConfirmed))
                    .toBeVisible()
                expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(window.innerWidth)
                const activePeriod = screen
                    .getByRole('tab', { name: labels.cabinet.periods.past, exact: false })
                    .element()
                expect(getComputedStyle(activePeriod).backgroundColor).not.toBe('rgba(0, 0, 0, 0)')

                for (const link of screen.getByRole('link').elements()) {
                    expect(link.getBoundingClientRect().height).toBeGreaterThanOrEqual(40)
                }

                const time = screen.container.querySelector('time')
                expect(time?.textContent).toContain('11')
                expect(time?.textContent).toContain(locale === 'ru' ? '09:30' : '9:30 AM')
                expect(time?.parentElement?.textContent).toContain('UTC+10')
                expect(time?.textContent).not.toContain('23:30')
                const card = screen.getByRole('list', { name: labels.cabinet.title }).element()
                expect(card.scrollWidth).toBeLessThanOrEqual(card.clientWidth)
            }
        } finally {
            await browserPage.viewport(1280, 720)
        }
    })

    it.each(['ru', 'en'] as const)(
        'показывает каждый серверный статус текстом: %s',
        async (locale) => {
            const labels = getMessages(locale).status.states
            const data = response([
                seat(1, { status: 'confirmed' }),
                seat(2, { status: 'pending_payment' }),
                seat(3, { status: 'cancelled' }),
                seat(4, { status: 'expired' }),
            ])
            const screen = await render(
                <CabinetList data={data} locale={locale} period="current" />,
            )

            for (const label of [
                labels.placeConfirmed,
                labels.bookingPending,
                labels.bookingCancelled,
                labels.bookingExpired,
            ]) {
                await expect.element(screen.getByText(label, { exact: true })).toBeVisible()
            }

            expect(screen.container.querySelectorAll('time')).toHaveLength(4)
        },
    )

    it.each(['ru', 'en'] as const)(
        'пагинация доступна с клавиатуры и сохраняет период: %s',
        async (locale) => {
            const labels = getMessages(locale).cabinet
            const screen = await render(
                <CabinetList
                    data={response([seat(1)], { page: 2, pageSize: 20, totalItems: 45 })}
                    locale={locale}
                    period="past"
                />,
            )
            const previous = screen
                .getByRole('link', {
                    name: labels.pagePosition.replace('{page}', '3').replace('{pages}', '3'),
                })
                .element()
            await expectPaginationSpacing(
                screen.getByRole('navigation', { name: labels.pagination }).element(),
            )
            const next = screen.getByRole('link', { name: labels.nextPage }).element()
            const activate = vi.fn((event: Event) => event.preventDefault())
            next.addEventListener('click', activate, { once: true })
            previous.focus()
            await userEvent.keyboard('{Tab}')
            expect(document.activeElement).toBe(next)
            expect(getComputedStyle(next).outlineStyle).not.toBe('none')
            await userEvent.keyboard('{Enter}')
            expect(activate).toHaveBeenCalledTimes(1)
            expect(next).toHaveAttribute('href', `/${locale}/cabinet?period=past&page=3`)
        },
    )

    it.each(['ru', 'en'] as const)(
        'передаёт раздел и страницу при смене языка: %s',
        async (locale) => {
            const other = locale === 'ru' ? 'en' : 'ru'
            nextNavigationMock.pathname = `/${locale}/cabinet`
            nextNavigationMock.searchParams = new URLSearchParams('period=past&page=2')
            const screen = await render(
                <LocaleToggle labels={getMessages(locale).shell} locale={locale} />,
            )
            await screen
                .getByRole('button', { name: other === 'ru' ? 'RU, Русский' : 'EN, English' })
                .click()
            expect(setLocale).toHaveBeenCalledExactlyOnceWith(
                other,
                `/${locale}/cabinet?period=past&page=2`,
            )
        },
    )
})

describe('Список собственных и оформленных мест', () => {
    it.each(['ru', 'en'] as const)(
        'показывает серверную пагинацию короткой страницы без повторного деления строк: %s',
        async (locale) => {
            const labels = getMessages(locale).cabinet
            const data = response([seat(3)], { page: 2, pageSize: 20, totalItems: 45 })
            const screen = await render(<CabinetList data={data} locale={locale} period="past" />)

            expect(
                screen.getByRole('list', { name: labels.title }).getByRole('listitem').elements(),
            ).toHaveLength(1)
            await expect
                .element(screen.getByRole('link', { name: labels.previousPage }))
                .toHaveAttribute('href', `/${locale}/cabinet?period=past`)
            await expect
                .element(screen.getByRole('link', { name: labels.nextPage }))
                .toHaveAttribute('href', `/${locale}/cabinet?period=past&page=3`)
            await screen.getByRole('tab', { name: labels.periods.current, exact: false }).click()
            expect(nextRouterMock.push).toHaveBeenCalledWith(`/${locale}/cabinet?period=current`, {
                scroll: false,
            })
            await expect
                .element(screen.getByRole('tab', { name: labels.periods.past, exact: false }))
                .toHaveAttribute('aria-selected', 'true')
            await expect
                .element(
                    screen.getByRole('link', {
                        name: labels.pagePosition.replace('{page}', '2').replace('{pages}', '3'),
                    }),
                )
                .toHaveAttribute('aria-current', 'page')
            expect(fetch).not.toHaveBeenCalled()
        },
    )

    it('сохраняет пустую страницу с ненулевым totalItems до явного перехода на первую', async () => {
        const labels = getMessages('ru').cabinet
        const data = response([], { page: 9, pageSize: 20, totalItems: 21 })
        const screen = await render(<CabinetList data={data} locale="ru" period="past" />)

        await expect.element(screen.getByText(labels.emptyPage)).toBeVisible()
        await expect.element(screen.getByText(labels.emptyPastTitle)).not.toBeInTheDocument()
        await expect
            .element(screen.getByRole('link', { name: labels.firstPage }))
            .toHaveAttribute('href', '/ru/cabinet?period=past')
        expect(fetch).not.toHaveBeenCalled()
    })

    it('показывает собственное место коллеги после первого подтверждённого входа без чтения группы', async () => {
        const own = seat(3)
        let confirmSession: (value: Response) => void = () => undefined
        vi.mocked(fetch).mockReturnValueOnce(
            new Promise((resolve) => {
                confirmSession = resolve
            }),
        )
        const screen = await render(verifiedList(response([own])))
        await expect
            .element(screen.getByText(own.participant.email, { exact: false }))
            .not.toBeInTheDocument()

        confirmSession(
            Response.json({ user: { id: ownerUserId, email: 'participant@example.org' } }),
        )
        await expect.element(screen.getByText(own.participant.name, { exact: false })).toBeVisible()
        await expect
            .element(screen.getByText(own.participant.email, { exact: false }))
            .toBeVisible()
        await expect
            .element(
                screen.getByRole('link', {
                    name: getMessages('ru').cabinet.registration,
                }),
            )
            .toHaveAttribute('href', `/ru/cabinet/event-registrations/${own.groupId}`)
        expect(screen.getByRole('listitem').elements()).toHaveLength(1)
        expect(fetch).toHaveBeenCalledExactlyOnceWith('/api/participant/session', {
            credentials: 'same-origin',
            cache: 'no-store',
        })
    })

    it('показывает каждое оформленное место автора без собственного участия на одном событии', async () => {
        const first = seat(3, { isGroupAuthor: true })
        const second = seat(5, { isGroupAuthor: true })
        const screen = await render(
            <CabinetList data={response([first, second])} locale="ru" period="current" />,
        )

        expect(screen.getByRole('listitem').elements()).toHaveLength(2)
        await expect
            .element(screen.getByText(first.participant.email, { exact: false }))
            .toBeVisible()
        await expect
            .element(screen.getByText(second.participant.email, { exact: false }))
            .toBeVisible()
        expect(
            screen
                .getByRole('list')
                .getByRole('link', { name: /^(Детали записи|Моё место)$/ })
                .elements()
                .map((link) => link.getAttribute('href')),
        ).toStrictEqual(
            [first, second].map((item) => `/ru/cabinet/event-registrations/${item.groupId}`),
        )
        expect(fetch).not.toHaveBeenCalled()
    })

    it('показывает собственное место автора один раз по ID, сохраняя порядок и другие места того же события', async () => {
        const own = seat(5, { isGroupAuthor: true })
        const colleague = seat(3, { isGroupAuthor: true })
        const data = response([own, colleague, { ...own }])
        const screen = await render(<CabinetList data={data} locale="ru" period="current" />)

        expect(screen.getByRole('listitem').elements()).toHaveLength(2)
        expect(screen.getByText(own.participant.email, { exact: false }).elements()).toHaveLength(1)
        expect(
            screen
                .getByRole('list')
                .getByRole('link', { name: /^(Детали записи|Моё место)$/ })
                .elements()
                .map((link) => link.getAttribute('href')),
        ).toStrictEqual(
            [own, colleague].map((item) => `/ru/cabinet/event-registrations/${item.groupId}`),
        )
        expect(data.items).toHaveLength(3)
    })

    it.each(['ROLE_ADMIN', 'ROLE_ORGANIZER'])(
        'показывает при %s только личную серверную выдачу без запроса общего реестра',
        async (role) => {
            vi.mocked(fetch).mockResolvedValueOnce(
                Response.json({
                    user: {
                        id: ownerUserId,
                        email: 'participant@example.org',
                        roles: ['ROLE_PARTICIPANT', role],
                    },
                }),
            )
            const own = seat(3)
            const managed = seat(5, { isGroupAuthor: true })
            const screen = await render(verifiedList(response([own, managed])))

            await expect
                .element(screen.getByText(own.participant.email, { exact: false }))
                .toBeVisible()
            await expect
                .element(screen.getByText(managed.participant.email, { exact: false }))
                .toBeVisible()
            expect(screen.getByRole('listitem').elements()).toHaveLength(2)
            expect(fetch).toHaveBeenCalledTimes(1)
            expect(fetch).toHaveBeenCalledWith('/api/participant/session', {
                credentials: 'same-origin',
                cache: 'no-store',
            })
        },
    )

    it.each(['current', 'past'] as const)(
        'сохраняет все серверные места раздела %s независимо от статуса, даты и часов браузера',
        async (period) => {
            const baseEvent = seat(1).event
            const items = [
                seat(5, {
                    status: 'cancelled',
                    event: { ...baseEvent, startsAt: '2000-01-01T00:00:00Z' },
                }),
                seat(3, {
                    status: 'expired',
                    event: { ...baseEvent, endsAt: '2099-12-11T00:00:00Z' },
                }),
                seat(7, { status: 'pending_payment', holdExpiresAt: '2000-01-01T00:00:00Z' }),
                seat(6),
            ]
            const screen = await render(
                <CabinetList data={response(items)} locale="ru" period={period} />,
            )

            expect(
                screen
                    .getByRole('list')
                    .getByRole('link', { name: /^(Детали записи|Моё место)$/ })
                    .elements()
                    .map((link) => link.getAttribute('href')),
            ).toStrictEqual(items.map((item) => `/ru/cabinet/event-registrations/${item.groupId}`))
            expect(fetch).not.toHaveBeenCalled()
        },
    )
})

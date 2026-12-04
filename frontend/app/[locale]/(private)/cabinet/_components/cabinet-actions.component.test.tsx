import type { MyRegistrationItem, RegistrationPayAction } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zMyRegistrationGroupResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { page as browserPage, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { CabinetActions } from '@/[locale]/(private)/cabinet/_components/cabinet-actions'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const now = Date.parse('2099-12-01T10:00:00Z')
const boundary = new Date(now + 1000).toISOString()

function pay(overrides: Partial<RegistrationPayAction> = {}): RegistrationPayAction {
    return {
        allowed: true,
        reason: null,
        groupId,
        paymentVersion: 3,
        amountMinor: 12_500,
        currency: 'RUB',
        holdExpiresAt: null,
        paymentStatusUrl: `/api/v1/registration-groups/${groupId}/payment-status`,
        ...overrides,
    }
}

function seat(overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return zMyRegistrationResponse.parse({
        registration: {
            registrationId,
            groupId,
            eventId: 'cabinet-event',
            isGroupAuthor: true,
            participant: { name: 'Participant', email: 'participant@example.test' },
            event: {
                title: 'Cabinet event',
                url: '/api/v1/ru/events/cabinet-event',
                startsAt: '2099-12-10T12:00:00Z',
                endsAt: null,
                timezone: 'Europe/Moscow',
                published: true,
                lastReschedule: null,
            },
            status: 'pending_payment',
            createdAt: '2099-12-01T09:55:00Z',
            amountMinor: 12_500,
            currency: 'RUB',
            holdExpiresAt: null,
            cancellation: null,
            financial: null,
            payment: null,
            refund: null,
            actions: {
                cancel: {
                    allowed: true,
                    reason: null,
                    cutoffAt: '2099-12-10T11:45:00Z',
                    financialConsequence: null,
                },
                pay: pay(),
            },
            ...overrides,
        },
    }).registration
}

function dataFor(kind: 'group' | 'place', item: MyRegistrationItem) {
    if (kind === 'place') {
        return { registration: item }
    }

    return zMyRegistrationGroupResponse.parse({
        group: {
            groupId,
            eventId: item.eventId,
            isGroupAuthor: true,
            event: item.event,
            amountMinor: item.amountMinor,
            currency: item.currency,
            holdExpiresAt: item.holdExpiresAt,
            seats: [item, { ...item, registrationId: ownerUserId }],
        },
    })
}

function interactive(kind: 'group' | 'place', item: MyRegistrationItem, locale: Locale) {
    const data = dataFor(kind, item)

    return (
        <ParticipantSessionContext value={testSession(ownerUserId)}>
            {'registration' in data ? (
                <TestQuerySnapshot
                    queryKey={participantKeys.detail(ownerUserId, 'place', locale, registrationId)}
                    data={data}
                >
                    <CabinetDetailReader
                        kind="place"

                        locale={locale}
                        resourceId={registrationId}
                    />
                </TestQuerySnapshot>
            ) : (
                <TestQuerySnapshot
                    queryKey={participantKeys.detail(ownerUserId, 'group', locale, groupId)}
                    data={data}
                >
                    <CabinetDetailReader
                        kind="group"

                        locale={locale}
                        resourceId={groupId}
                    />
                </TestQuerySnapshot>
            )}
        </ParticipantSessionContext>
    )
}

afterEach(() => {
    vi.useRealTimers()
    document.documentElement.removeAttribute('data-theme')
})

describe.each(['ru', 'en'] as const)('Серверные действия: %s', (locale) => {
    const labels = getMessages(locale).cabinet
    const payLabel = getMessages(locale).checkout.pay

    it.each(['place', 'group'] as const)(
        'открывает checkout исходной группы из %s без команды',
        async (kind) => {
            const fetchMock = vi
                .fn<typeof fetch>()
                .mockResolvedValue(Response.json(dataFor(kind, seat())))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(interactive(kind, seat(), locale))
            const link = screen
                .getByRole('link', {
                    name: `${payLabel} · ${eventPrice(pay(), locale)}`,
                    exact: true,
                })
                .first()
            await expect
                .element(link)
                .toHaveAttribute('href', `/${locale}/event-registrations/${groupId}/checkout`)
            const element = link.element()
            expect(
                screen.getByRole('link', { name: payLabel, exact: false }).elements(),
            ).toHaveLength(1)
            expect(element.closest('header')).not.toBeNull()
            element.focus()
            await expect.element(link).toHaveFocus()
            expect(element.getBoundingClientRect().height).toBeGreaterThanOrEqual(44)
            element.addEventListener('click', (event) => event.preventDefault(), { once: true })
            await userEvent.keyboard('{Enter}')
            expect(fetchMock.mock.calls.every((call) => call[1]?.method === 'GET')).toBe(true)
        },
    )

    it.each([
        'free',
        'hold_expired',
        'no_pending_seats',
        'payment_already_accounted',
        'awaiting_reconciliation',
    ] as const)('объясняет недоступную оплату по серверной причине %s', async (reason) => {
        const item = seat({ actions: { ...seat().actions, pay: pay({ allowed: false, reason }) } })

        if (reason === 'free') {
            item.amountMinor = 0
            item.currency = null
        } else if (reason === 'hold_expired') {
            item.status = 'expired'
        } else if (reason === 'no_pending_seats') {
            item.status = 'confirmed'
        } else if (reason === 'payment_already_accounted') {
            item.status = 'confirmed'
            item.payment = [
                {
                    paymentId: ownerUserId,
                    status: 'succeeded',
                    amountMinor: item.amountMinor,
                    currency: 'RUB',
                    capturedAt: '2026-12-01T10:00:00Z',
                    accountedAt: '2026-12-01T10:00:00Z',
                    signedSuccessReceivedAt: '2026-12-01T10:00:00Z',
                    reviewStatus: 'not_required',
                },
            ]
        }

        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        const messages = getMessages(locale)
        const expected = {
            free: messages.booking.free,
            hold_expired: messages.status.states.bookingExpired,
            no_pending_seats: messages.status.states.placeConfirmed,
            payment_already_accounted: messages.status.states.paymentPaid,
            awaiting_reconciliation: labels.actions.payReasons.awaiting_reconciliation,
        }[reason]
        await expect.element(screen.getByText(expected, { exact: false }).first()).toBeVisible()
        await expect
            .element(screen.getByRole('link', { name: payLabel, exact: false }))
            .not.toBeInTheDocument()
    })

    it.each([null, pay()])(
        'не даёт коллеге предложение группы даже при ошибочном pay=%j',
        async (payment) => {
            const item = seat({
                isGroupAuthor: false,
                actions: { ...seat().actions, pay: payment },
            })
            const screen = await render(<CabinetPlace item={item} locale={locale} />)
            await expect
                .element(screen.getByRole('region', { name: labels.placeRecord.details }))
                .toMatchTextContent(labels.placeRecord.payerAuthor)
            expect(screen.container.querySelector('a[href*="registration-groups"]')).toBeNull()
            expect(screen.container.textContent).not.toContain('payment-status')
            await expect
                .element(screen.getByRole('link', { name: payLabel, exact: false }))
                .not.toBeInTheDocument()
        },
    )

    it.each(['cancelled', 'expired', 'cancellation_closed'] as const)(
        'объясняет серверный запрет отмены: %s',
        async (reason) => {
            const actions = {
                ...seat().actions,
                cancel: { ...seat().actions.cancel, allowed: false, reason },
            }
            const screen = await render(
                <CabinetActions actions={actions} locale={locale} isGroupAuthor />,
            )
            await expect
                .element(screen.getByText(labels.actions.cancelReasons[reason]))
                .toBeVisible()
            expect(screen.container.querySelector('button')).toBeNull()
        },
    )

    it('сохраняет причину cutoff у подтверждённого места без повторной кнопки оплаты', async () => {
        const item = seat({
            status: 'confirmed',
            actions: {
                cancel: { ...seat().actions.cancel, allowed: false, reason: 'cancellation_closed' },
                pay: null,
            },
        })
        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        await expect
            .element(screen.getByText(labels.actions.cancelReasons.cancellation_closed))
            .toBeVisible()
        expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
        expect(
            screen.getByRole('button', { name: labels.cancellationPreview.open }).elements(),
        ).toHaveLength(0)
    })

    it('объясняет истечение статусом и не возвращает общую фразу о недоступной отмене', async () => {
        const item = seat({
            status: 'expired',
            actions: {
                cancel: { ...seat().actions.cancel, allowed: false, reason: 'expired' },
                pay: pay({ allowed: false, reason: 'hold_expired' }),
            },
        })
        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        await expect
            .element(
                screen.getByText(getMessages(locale).status.states.bookingExpired, { exact: true }),
            )
            .toBeVisible()
        expect(screen.container.textContent).not.toContain(labels.actions.cancelReasons.unavailable)
        expect(screen.container.textContent).not.toContain(labels.actions.cancelReasons.expired)
        expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
    })

    it('при неизвестной причине сохраняет безопасное объяснение без действия', async () => {
        const screen = await render(
            <CabinetActions
                actions={{
                    cancel: { ...seat().actions.cancel, allowed: false, reason: null },
                    pay: pay({ allowed: false, reason: null }),
                }}
                locale={locale}
                isGroupAuthor
            />,
        )
        await expect.element(screen.getByText(labels.actions.payReasons.unavailable)).toBeVisible()
        await expect
            .element(screen.getByText(labels.actions.cancelReasons.unavailable))
            .toBeVisible()
        expect(screen.container.querySelector('a,button')).toBeNull()
    })

    describe.each(['place', 'group'] as const)('Перечитывание %s', (kind) => {
        it('убирает оплату по свежему запрету GET на границе брони', async () => {
            vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
            vi.setSystemTime(now)
            const item = seat({
                holdExpiresAt: boundary,
                actions: { ...seat().actions, pay: pay({ holdExpiresAt: boundary }) },
            })
            const updated = {
                ...item,
                actions: {
                    ...item.actions,
                    pay: pay({ allowed: false, reason: 'hold_expired', holdExpiresAt: boundary }),
                },
            }
            const fetchMock = vi.fn().mockResolvedValue(Response.json(dataFor(kind, updated)))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(interactive(kind, item, locale))
            expect(screen.container.querySelector('a[href*="checkout"]')).not.toBeNull()
            await vi.advanceTimersByTimeAsync(1000)
            vi.useRealTimers()
            await expect
                .element(
                    screen
                        .getByText(
                            kind === 'place'
                                ? labels.actions.payReasons.hold_expired
                                : getMessages(locale).status.states.bookingPending,
                            { exact: true },
                        )
                        .first(),
                )
                .toBeVisible()
            await expect
                .element(screen.getByRole('link', { name: payLabel, exact: false }))
                .not.toBeInTheDocument()
            expect(fetchMock).toHaveBeenCalledTimes(1)
            expect(fetchMock.mock.calls[0]?.[1]).toMatchObject({ method: 'GET', cache: 'no-store' })
        })

        it.each(['cutoff', 'hold'] as const)(
            'ровно на %s читает один ресурс без POST и не меняет статус локально',
            async (deadline) => {
                vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
                vi.setSystemTime(now)
                const item = seat({
                    holdExpiresAt: deadline === 'hold' ? boundary : null,
                    actions: {
                        cancel: {
                            ...seat().actions.cancel,
                            cutoffAt:
                                deadline === 'cutoff' ? boundary : seat().actions.cancel.cutoffAt,
                        },
                        pay: pay({ holdExpiresAt: deadline === 'hold' ? boundary : null }),
                    },
                })
                const fetchMock = vi.fn().mockResolvedValue(Response.json(dataFor(kind, item)))
                vi.stubGlobal('fetch', fetchMock)
                const screen = await render(interactive(kind, item, locale))
                expect(fetchMock).not.toHaveBeenCalled()
                await vi.advanceTimersByTimeAsync(999)
                expect(fetchMock).not.toHaveBeenCalled()
                await vi.advanceTimersByTimeAsync(1)
                expect(fetchMock).toHaveBeenCalledExactlyOnceWith(
                    `/api/participant/${kind === 'place' ? 'registrations' : 'registration-groups'}/${kind === 'place' ? registrationId : groupId}?locale=${locale}`,
                    expect.objectContaining({
                        method: 'GET',
                        cache: 'no-store',
                        credentials: 'same-origin',
                        headers: { 'x-participant-owner-id': ownerUserId },
                    }),
                )
                await vi.advanceTimersByTimeAsync(10_000)
                expect(fetchMock).toHaveBeenCalledTimes(1)
                vi.useRealTimers()
                expect(screen.container.querySelector('a[href*="checkout"]')).not.toBeNull()
                expect(screen.container.textContent).not.toContain(
                    labels.actions.payReasons.hold_expired,
                )
                expect(screen.container.textContent).not.toContain(
                    labels.actions.cancelReasons.cancellation_closed,
                )
                await expect
                    .element(
                        screen
                            .getByText(getMessages(locale).status.states.bookingPending, {
                                exact: true,
                            })
                            .first(),
                    )
                    .toMatchTextContent(getMessages(locale).status.states.bookingPending)
            },
        )

        it('null не создаёт новый срок, дальняя дата не переполняет таймер, уход отменяет чтение', async () => {
            vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
            vi.setSystemTime(now)
            const fetchMock = vi.fn()
            vi.stubGlobal('fetch', fetchMock)
            const item = seat({
                actions: {
                    ...seat().actions,
                    cancel: { ...seat().actions.cancel, cutoffAt: '2100-12-10T11:45:00Z' },
                },
            })
            const screen = await render(interactive(kind, item, locale))
            await vi.advanceTimersByTimeAsync(16 * 60 * 1000)
            expect(fetchMock).not.toHaveBeenCalled()
            await screen.unmount()
            await vi.advanceTimersByTimeAsync(400 * 24 * 60 * 60 * 1000)
            expect(fetchMock).not.toHaveBeenCalled()
        })

        it('применяет новые actions из GET, сохраняя исходный срок', async () => {
            const item = seat({
                holdExpiresAt: boundary,
                actions: { ...seat().actions, pay: pay({ holdExpiresAt: boundary }) },
            })
            const updated = {
                ...item,
                actions: {
                    cancel: { ...item.actions.cancel, allowed: false, reason: 'expired' as const },
                    pay: pay({ allowed: false, reason: 'hold_expired', holdExpiresAt: boundary }),
                },
            }
            const fetchMock = vi.fn().mockResolvedValue(Response.json(dataFor(kind, updated)))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(interactive(kind, item, locale))

            if (kind === 'place') {
                globalThis.dispatchEvent(new Event('focus'))
            } else {
                screen
                    .getByRole('button', { name: labels.groupDetails.refresh })
                    .element()
                    .dispatchEvent(new MouseEvent('click', { bubbles: true }))
            }

            await expect
                .element(
                    screen
                        .getByText(
                            kind === 'place'
                                ? labels.actions.payReasons.hold_expired
                                : getMessages(locale).status.states.bookingPending,
                            { exact: true },
                        )
                        .first(),
                )
                .toBeVisible()
            await expect
                .element(
                    screen
                        .getByText(
                            kind === 'place'
                                ? labels.actions.cancelReasons.expired
                                : getMessages(locale).status.states.bookingPending,
                            { exact: true },
                        )
                        .first(),
                )
                .toBeVisible()
            expect(fetchMock).toHaveBeenCalledTimes(1)
            await expect
                .element(screen.getByRole('link', { name: payLabel, exact: false }))
                .not.toBeInTheDocument()
        })

        it('при сбое на прошедшей границе сохраняет данные и не запускает цикл', async () => {
            vi.useFakeTimers({ toFake: ['Date', 'setTimeout', 'clearTimeout'] })
            vi.setSystemTime(now + 2000)
            const item = seat({ holdExpiresAt: boundary })
            const fetchMock = vi.fn().mockRejectedValue(new Error('offline'))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(interactive(kind, item, locale))
            await vi.advanceTimersByTimeAsync(60_000)
            expect(fetchMock).toHaveBeenCalledTimes(1)
            vi.useRealTimers()
            await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.refreshFailed)
            expect(screen.container.textContent).toContain(item.participant.email)
            expect(screen.container.textContent).not.toContain(
                labels.actions.payReasons.hold_expired,
            )
        })
    })

    it.each(['light', 'dark'])('причины читаемы на узких и широких экранах: %s', async (theme) => {
        document.documentElement.dataset.theme = theme
        const item = seat({
            actions: {
                cancel: { ...seat().actions.cancel, allowed: false, reason: 'cancellation_closed' },
                pay: pay({ allowed: false, reason: 'awaiting_reconciliation' }),
            },
        })
        const screen = await render(
            <main className="eventhub-container">
                <CabinetPlace item={item} locale={locale} />
            </main>,
        )

        try {
            for (const width of [320, 390, 768, 1440, 1920]) {
                await browserPage.viewport(width, 900)
                await expect
                    .element(screen.getByText(labels.actions.payReasons.awaiting_reconciliation))
                    .toBeVisible()
                expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                    globalThis.innerWidth,
                )
            }

            await browserPage.viewport(390, 900)
            screen.getByRole('region', { name: labels.actions.title }).element().scrollIntoView()
            await browserPage.screenshot({
                path: `../../../../../test-results/cabinet-actions-${locale}-${theme}.png`,
            })
        } finally {
            await browserPage.viewport(1280, 720)
        }
    })
})

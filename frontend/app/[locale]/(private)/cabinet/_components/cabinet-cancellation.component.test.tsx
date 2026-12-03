import type {
    CancellationConsequence,
    CancelRegistrationResponse,
    MyRegistrationItem,
} from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zCancelRegistrationResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page as browserPage, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { cancellationOperationContextKey } from '#/modules/participant-session/operation-context'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { formatDateTime } from '#/utils/date'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const otherRegistrationId = '019b1000-0000-7000-8000-000000000005'
const groupId = '019b1000-0000-7000-8000-000000000004'

beforeEach(() => sessionStorage.removeItem(cancellationOperationContextKey))
afterEach(() => {
    sessionStorage.removeItem(cancellationOperationContextKey)
    document.documentElement.removeAttribute('data-theme')
})

function consequence(status: CancellationConsequence['status']): CancellationConsequence {
    return {
        status,
        reason: status === 'not_required' ? 'free_seat' : null,
        amountMinor: {
            not_required: 0,
            full_refund: 12_345,
            no_refund: 0,
            awaiting_reconciliation: null,
        }[status],
        currency: status === 'not_required' ? null : 'RUB',
    }
}

function seat(overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return zMyRegistrationResponse.parse({
        registration: {
            registrationId,
            groupId,
            eventId: 'cancellation-event',
            isGroupAuthor: false,
            participant: { name: 'Selected participant', email: 'selected@example.test' },
            event: {
                title: 'Fresh event',
                url: '/api/v1/ru/events/cancellation-event',
                startsAt: '2099-12-10T12:00:00Z',
                endsAt: null,
                timezone: 'Asia/Tokyo',
                published: true,
                lastReschedule: null,
            },
            status: 'confirmed',
            createdAt: '2099-12-01T10:00:00Z',
            holdExpiresAt: null,
            amountMinor: 99_999,
            currency: 'RUB',
            cancellation: null,
            financial: null,
            payment: null,
            refund: null,
            actions: {
                cancel: {
                    allowed: true,
                    reason: null,
                    cutoffAt: '2099-12-10T11:45:00Z',
                    financialConsequence: consequence('full_refund'),
                },
                pay: null,
            },
            ...overrides,
        },
    }).registration
}

function view(locale: Locale, owner = ownerUserId, id = registrationId) {
    return (
        <ParticipantSessionContext
            value={{ ownerUserId: owner, runProtected: async (_owner, operation) => operation() }}
        >
            <CabinetCancellation registrationId={id} locale={locale} />
        </ParticipantSessionContext>
    )
}

function accepted(overrides: Partial<CancelRegistrationResponse> = {}): CancelRegistrationResponse {
    return zCancelRegistrationResponse.parse({
        cancellation: {
            cancellationId: '019b1000-0000-7000-8000-000000000010',
            registrationId,
            groupId,
            status: 'cancelled',
            cancelledAt: '2026-12-01T10:00:00Z',
            actorId: ownerUserId,
            startsAtAtCancellation: '2026-12-02T10:00:00Z',
            refundWindow: 'at_or_before_24h',
        },
        financial: { status: 'not_required', reason: 'free_seat', payments: [], refunds: [] },
        refunds: [],
        ...overrides,
    })
}

function cancelledSeat(result: CancelRegistrationResponse): MyRegistrationItem {
    const item = seat({
        status: 'cancelled',
        cancellation: result.cancellation,
        financial: result.financial,
        refund: result.refunds.length === 0 ? null : result.refunds,
    })
    item.actions.cancel = {
        ...item.actions.cancel,
        allowed: false,
        reason: 'cancelled',
        financialConsequence: null,
    }
    return item
}

describe.each(['ru', 'en'] as const)('Доступность отмены: %s', (locale) => {
    const labels = getMessages(locale).cabinet
    const preview = labels.cancellationPreview
    const result = labels.cancellationResult

    it('открывает безопасное действие, удерживает Tab/Shift+Tab и возвращает фокус после Escape без POST', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValue(Response.json({ registration: seat() }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const trigger = screen.getByRole('button', { name: preview.open })
        trigger.element().focus()
        await userEvent.keyboard('{Enter}')
        const dialog = screen.getByRole('dialog', { name: preview.title })
        const keep = dialog.getByRole('button', { name: preview.keep })
        const checkbox = dialog.getByRole('checkbox', { name: preview.acknowledge })
        await expect.element(dialog).toHaveAccessibleDescription(preview.description)
        await expect.element(keep).toHaveFocus()
        await expect.element(checkbox).toBeVisible()
        await userEvent.keyboard('{Shift>}{Tab}{/Shift}')
        await expect.element(checkbox).toHaveFocus()
        await userEvent.keyboard('{Tab}')
        await expect.element(keep).toHaveFocus()
        await userEvent.keyboard('{Tab}{Space}{Tab}')
        await expect.element(dialog.getByRole('button', { name: preview.confirm })).toHaveFocus()
        await userEvent.keyboard('{Tab}')
        await expect.element(keep).toHaveFocus()
        await userEvent.keyboard('{Escape}')
        await expect.element(dialog).not.toBeInTheDocument()
        await expect.element(trigger).toHaveFocus()
        expect(fetchMock.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
    })

    it('сохраняет фокус при отправке, объявляет результат после Escape и не прерывает POST', async () => {
        const pending = Promise.withResolvers<Response>()
        const final = accepted()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockReturnValueOnce(pending.promise)
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(final) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const closedAnnouncement = screen.getByRole('status', { name: result.announcement })
        const stableClosedRegion = closedAnnouncement.element()
        await screen.getByRole('button', { name: preview.open }).click()
        const dialog = screen.getByRole('dialog', { name: preview.title })
        await dialog.getByRole('checkbox').click()
        const confirm = dialog.getByRole('button', { name: preview.confirm })
        confirm.element().focus()
        await userEvent.keyboard('{Enter}')
        const close = dialog.getByRole('button', { name: result.close })
        await expect.element(close).toHaveFocus()
        const announcement = dialog.getByRole('status', { name: result.announcement })
        await expect.element(announcement).toHaveTextContent(result.submitting)
        await expect.element(announcement).toHaveAttribute('aria-live', 'polite')
        await expect.element(announcement).toHaveAttribute('aria-atomic', 'true')
        await userEvent.keyboard('{Tab}')
        await expect.element(close).toHaveFocus()
        await userEvent.keyboard('{Escape}')
        const trigger = screen.getByRole('button', { name: result.open })
        await expect.element(trigger).toHaveFocus()
        await expect.element(closedAnnouncement).toHaveTextContent(result.submitting)
        const saved = sessionStorage.getItem(cancellationOperationContextKey)
        expect(saved).not.toBeNull()
        expect(fetchMock.mock.calls[1]?.[1]?.signal?.aborted).not.toBe(true)
        pending.resolve(Response.json(final))
        await expect.element(closedAnnouncement).toHaveTextContent(result.accepted)
        expect(closedAnnouncement.element()).toBe(stableClosedRegion)
        await expect.element(trigger).toHaveFocus()
        await screen.rerender(
            <ParticipantSessionContext
                value={{ ownerUserId, runProtected: async (_owner, operation) => operation() }}
            >
                <CabinetCancellation
                    registrationId={registrationId}
                    locale={locale}
                    allowed={false}
                />
            </ParticipantSessionContext>,
        )
        await trigger.click()
        await expect.element(dialog.getByText(result.accepted)).toBeVisible()
        await userEvent.keyboard('{Escape}')
        await expect.element(trigger).toHaveFocus()
        expect(
            fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST'),
        ).toHaveLength(1)
        expect(sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
    })

    it('сохраняет live region и безопасный фокус при повторе неудачного чтения прогноза', async () => {
        const pending = Promise.withResolvers<Response>()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(new Response(null, { status: 500 }))
            .mockReturnValueOnce(pending.promise)
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: preview.open }).click()
        const dialog = screen.getByRole('dialog')
        await expect.element(dialog.getByRole('alert')).toHaveTextContent(preview.failed)
        const stableRegion = dialog.getByRole('alert').element()
        const read = dialog.getByRole('button', { name: labels.retryRead })
        read.element().focus()
        await userEvent.keyboard('{Enter}')
        await expect.element(dialog.getByRole('status')).toHaveTextContent(preview.loading)
        await expect.element(dialog.getByRole('button', { name: preview.keep })).toHaveFocus()
        pending.resolve(Response.json({ registration: seat() }))
        await expect.element(dialog.getByRole('status')).toHaveTextContent(preview.ready)
        expect(dialog.getByRole('status').element()).toBe(stableRegion)
        await expect.element(dialog.getByRole('button', { name: preview.keep })).toHaveFocus()
        expect(fetchMock.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(true)
    })

    it('обновляет существующий live region без переноса фокуса после ответа и повторного чтения', async () => {
        const pending = Promise.withResolvers<Response>()
        const refresh = Promise.withResolvers<Response>()
        const final = accepted()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockReturnValueOnce(pending.promise)
            .mockReturnValueOnce(refresh.promise)
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: preview.open }).click()
        const dialog = screen.getByRole('dialog')
        await dialog.getByRole('checkbox').click()
        await dialog.getByRole('button', { name: preview.confirm }).click()
        const announcement = dialog.getByRole('status', { name: result.announcement })
        await expect.element(announcement).toHaveTextContent(result.submitting)
        const stableRegion = announcement.element()
        const close = dialog.getByRole('button', { name: result.close })
        await expect.element(close).toHaveFocus()
        pending.resolve(Response.json(final))
        await expect.element(announcement).toHaveTextContent(result.accepted)
        expect(announcement.element()).toBe(stableRegion)
        await expect.element(close).toHaveFocus()
        refresh.resolve(Response.json({ registration: cancelledSeat(final) }))
        await expect.element(dialog.getByRole('button', { name: labels.retryRead })).toBeEnabled()
        await expect.element(close).toHaveFocus()
        await userEvent.keyboard('{Shift>}{Tab}{/Shift}')
        await expect.element(dialog.getByRole('button', { name: labels.retryRead })).toHaveFocus()
        await userEvent.keyboard('{Tab}')
        await expect.element(close).toHaveFocus()
    })

    it('сохраняет ключ после Escape и возвращает фокус на безопасное действие при явном повторе неизвестного исхода', async () => {
        const pending = Promise.withResolvers<Response>()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockRejectedValueOnce(new Error('offline'))
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockReturnValueOnce(pending.promise)
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(accepted()) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: preview.open }).click()
        const dialog = screen.getByRole('dialog')
        await dialog.getByRole('checkbox').click()
        await dialog.getByRole('button', { name: preview.confirm }).click()
        await expect
            .element(dialog.getByRole('status', { name: result.announcement }))
            .toHaveTextContent(result.unknown)
        const retry = dialog.getByRole('button', { name: result.retryOperation })
        await expect.element(retry).toBeEnabled()
        const context = sessionStorage.getItem(cancellationOperationContextKey)
        await userEvent.keyboard('{Escape}')
        await expect.element(screen.getByRole('button', { name: result.open })).toHaveFocus()
        await expect
            .element(screen.getByRole('status', { name: result.announcement }))
            .toHaveTextContent(result.unknown)
        expect(sessionStorage.getItem(cancellationOperationContextKey)).toBe(context)
        await screen.getByRole('button', { name: result.open }).click()
        retry.element().focus()
        await userEvent.keyboard('{Enter}')
        await expect.element(dialog.getByRole('button', { name: result.close })).toHaveFocus()
        pending.resolve(Response.json(accepted()))
        await expect.element(dialog.getByText(result.accepted)).toBeVisible()
        expect(fetchMock.mock.calls[3]?.[1]?.headers).toStrictEqual(
            fetchMock.mock.calls[1]?.[1]?.headers,
        )
    })

    it('возвращает фокус к результату, когда инициатор больше не доступен', async () => {
        vi.stubGlobal(
            'fetch',
            vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(Response.json({ registration: seat() }))
                .mockResolvedValueOnce(Response.json(accepted()))
                .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(accepted()) })),
        )
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: preview.open }).click()
        const dialog = screen.getByRole('dialog')
        await dialog.getByRole('checkbox').click()
        await dialog.getByRole('button', { name: preview.confirm }).click()
        await expect.element(dialog.getByText(result.accepted)).toBeVisible()
        const trigger = screen.container.querySelector<HTMLButtonElement>(
            '[data-slot="dialog-trigger"]',
        )!
        trigger.disabled = true
        await userEvent.keyboard('{Escape}')
        const announcement = screen.getByRole('status', { name: result.announcement })
        await expect.element(announcement).toHaveFocus()
        await expect.element(announcement).toBeVisible()
        await expect.element(announcement).toHaveTextContent(result.accepted)
    })

    it.each(['light', 'dark'])(
        'сохраняет длинные последствия, размеры целей и видимый фокус в теме %s',
        async (theme) => {
            document.documentElement.dataset.theme = theme
            const item = seat({
                participant: {
                    name: 'ДлинноеИмяУчастника'.repeat(12),
                    email: `${'participant'.repeat(20)}@example.test`,
                },
            })
            item.event.title = 'ДлинноеНазваниеМероприятия'.repeat(14)
            const final = accepted()
            vi.stubGlobal(
                'fetch',
                vi
                    .fn<typeof fetch>()
                    .mockResolvedValueOnce(Response.json({ registration: item }))
                    .mockResolvedValueOnce(Response.json(final))
                    .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(final) })),
            )
            const screen = await render(view(locale))
            await screen.getByRole('button', { name: preview.open }).click()
            const dialog = screen.getByRole('dialog')
            await expect.element(dialog.getByText(item.participant.email)).toBeVisible()

            try {
                for (const width of [320, 390, 768, 1440, 1920]) {
                    await browserPage.viewport(width, 640)
                    const element = dialog.element()
                    expect(element.scrollWidth).toBeLessThanOrEqual(element.clientWidth)
                    const bounds = element.getBoundingClientRect()
                    expect(bounds.left).toBeGreaterThanOrEqual(0)
                    expect(bounds.right).toBeLessThanOrEqual(window.innerWidth)
                    await expect
                        .poll(() => element.getBoundingClientRect().top)
                        .toBeGreaterThanOrEqual(0)
                    await expect
                        .poll(() => element.getBoundingClientRect().bottom)
                        .toBeLessThanOrEqual(window.innerHeight)
                    const keep = dialog.getByRole('button', { name: preview.keep })
                    keep.element().focus()
                    await userEvent.keyboard('{Tab}')
                    const checkbox = dialog.getByRole('checkbox')
                    await expect.element(checkbox).toHaveFocus()
                    expect(getComputedStyle(checkbox.element()).outlineStyle).toBe('solid')
                    expect(getComputedStyle(checkbox.element()).outlineWidth).toBe('3px')

                    for (const target of [
                        ...dialog.getByRole('button').elements(),
                        checkbox.element(),
                    ]) {
                        await expect
                            .poll(() => target.getBoundingClientRect().height)
                            .toBeGreaterThanOrEqual(44)
                    }
                }

                await browserPage.viewport(320, 640)
                dialog.element().scrollTop = 0
                await browserPage.screenshot({
                    path: `../../../../../test-results/cabinet-cancellation-${locale}-${theme}-preview-320.png`,
                })
                await dialog.getByRole('checkbox').click()
                await dialog.getByRole('button', { name: preview.confirm }).click()
                await expect.element(dialog.getByText(result.accepted)).toBeVisible()
                expect(dialog.element().scrollWidth).toBeLessThanOrEqual(
                    dialog.element().clientWidth,
                )
                const close = dialog.getByRole('button', { name: result.close })
                const read = dialog.getByRole('button', { name: labels.retryRead })
                await expect.element(read).toBeEnabled()
                close.element().focus()
                await userEvent.keyboard('{Shift>}{Tab}{/Shift}')
                await expect.element(read).toHaveFocus()
                expect(getComputedStyle(read.element()).outlineStyle).toBe('solid')
                expect(getComputedStyle(read.element()).outlineWidth).toBe('3px')
                expect(dialog.element().scrollWidth).toBeLessThanOrEqual(
                    dialog.element().clientWidth,
                )
                await browserPage.screenshot({
                    path: `../../../../../test-results/cabinet-cancellation-${locale}-${theme}-result-320.png`,
                })
            } finally {
                await browserPage.viewport(1280, 720)
            }
        },
    )
})

const timingFixtures = [
    {
        name: 'ровно 15 минут',
        cancelledAt: '2030-01-15T11:45:00Z',
        startsAt: '2030-01-15T12:00:00Z',
        capturedAt: '2030-01-15T11:00:00Z',
        window: 'less_than_24h',
        financial: 'no_refund',
    },
    {
        name: 'больше 24 часов, списание раньше',
        cancelledAt: '2026-12-01T09:59:59Z',
        startsAt: '2026-12-02T10:00:00Z',
        capturedAt: '2026-12-01T09:00:00Z',
        window: 'at_or_before_24h',
        financial: 'refund_pending',
    },
    {
        name: 'ровно 24 часа, списание раньше',
        cancelledAt: '2026-12-01T10:00:00Z',
        startsAt: '2026-12-02T10:00:00Z',
        capturedAt: '2026-12-01T09:00:00Z',
        window: 'at_or_before_24h',
        financial: 'refund_pending',
    },
    {
        name: 'меньше 24 часов, списание раньше',
        cancelledAt: '2026-12-01T10:00:01Z',
        startsAt: '2026-12-02T10:00:00Z',
        capturedAt: '2026-12-01T09:00:00Z',
        window: 'less_than_24h',
        financial: 'no_refund',
    },
    {
        name: 'списание равно отмене на 24 часах',
        cancelledAt: '2030-01-15T12:00:00.750000Z',
        startsAt: '2030-01-16T12:00:00.750000Z',
        capturedAt: '2030-01-15T12:00:00.750000Z',
        window: 'at_or_before_24h',
        financial: 'refund_pending',
    },
    {
        name: 'списание равно отмене внутри 24 часов',
        cancelledAt: '2030-01-15T12:00:00.750001Z',
        startsAt: '2030-01-16T12:00:00.750000Z',
        capturedAt: '2030-01-15T12:00:00.750001Z',
        window: 'less_than_24h',
        financial: 'no_refund',
    },
    {
        name: 'позднее списание внутри 24 часов',
        cancelledAt: '2030-01-15T12:00:00.250000Z',
        startsAt: '2030-01-16T11:00:00Z',
        capturedAt: '2030-01-15T12:00:00.750000Z',
        window: 'less_than_24h',
        financial: 'refund_pending',
    },
] as const

describe.each(['ru', 'en'] as const)('Окончательный результат отмены: %s', (locale) => {
    const labels = getMessages(locale).cabinet
    const previewText = labels.cancellationPreview
    const text = labels.cancellationResult

    async function confirm(screen: Awaited<ReturnType<typeof render>>) {
        await screen.getByRole('button', { name: previewText.open }).click()
        const dialog = screen.getByRole('dialog', { name: previewText.title })
        await expect
            .element(dialog.getByRole('button', { name: previewText.confirm }))
            .toBeDisabled()
        await dialog.getByRole('checkbox', { name: previewText.acknowledge }).click()
        await dialog.getByRole('button', { name: previewText.confirm }).click()
        return dialog
    }

    it('обновляет открытую карточку после закрытия результата отмены', async () => {
        const final = accepted()
        const initial = seat()
        let current = initial
        vi.stubGlobal(
            'fetch',
            vi.fn(async (_url: string, options: RequestInit) => {
                if (options.method === 'POST') {
                    current = cancelledSeat(final)
                    return Response.json(final)
                }
                return Response.json({ registration: current })
            }),
        )
        const screen = await render(
            <ParticipantSessionContext
                value={{ ownerUserId, runProtected: async (_owner, action) => action() }}
            >
                <CabinetDetailReader
                    kind="place"
                    resourceId={registrationId}
                    locale={locale}
                    initialData={{ registration: initial }}
                />
            </ParticipantSessionContext>,
        )
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        await dialog.getByRole('button', { name: text.close }).click()
        await expect
            .element(
                screen
                    .getByText(getMessages(locale).status.states.bookingCancelled, { exact: true })
                    .first(),
            )
            .toBeVisible()
    })

    it.each(timingFixtures)('показывает ответ серверной фикстуры: $name', async (fixture) => {
        const result = accepted()
        result.cancellation = {
            ...result.cancellation,
            cancelledAt: fixture.cancelledAt,
            startsAtAtCancellation: fixture.startsAt,
            refundWindow: fixture.window,
        }
        const refund = {
            refundId: '019b1000-0000-7000-8000-000000000011',
            paymentId: '019b1000-0000-7000-8000-000000000012',
            status: 'reserved' as const,
            reason: 'cancelled_share' as const,
            amountMinor: '900719925474099301',
            currency: 'RUB',
        }
        result.refunds = fixture.financial === 'refund_pending' ? [refund] : []
        result.financial = {
            status: fixture.financial,
            reason: fixture.financial === 'no_refund' ? 'less_than_24_hours' : null,
            payments: [
                {
                    paymentId: refund.paymentId,
                    status: 'succeeded',
                    amountMinor: refund.amountMinor,
                    currency: 'RUB',
                    capturedAt: fixture.capturedAt,
                    accountedAt: '2031-01-01T00:00:00Z',
                    signedSuccessReceivedAt: '2031-01-01T00:00:00Z',
                    reviewStatus: 'not_required',
                },
            ],
            refunds: result.refunds,
        }
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(Response.json(zCancelRegistrationResponse.parse(result)))
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(result) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        await expect.element(dialog.getByText(text.outcomes[fixture.financial])).toBeVisible()
        await expect
            .element(dialog.getByText(labels.cancellationSnapshot.windows[fixture.window]))
            .toBeVisible()
        await expect
            .element(dialog.getByRole('region', { name: previewText.forecast }))
            .not.toBeInTheDocument()
        await expect.element(dialog.getByRole('checkbox')).not.toBeInTheDocument()
        expect(dialog.element().querySelector('time')?.dateTime).toBe(fixture.cancelledAt)
        expect(
            [...dialog.element().querySelectorAll('time')].map((time) => time.dateTime),
        ).toContain(fixture.startsAt)

        expect(dialog.element().textContent?.includes(eventPrice(refund, locale))).toBe(
            result.refunds.length > 0,
        )
        await expect.element(dialog.getByText(labels.place.refundPayer)).toBeVisible()

        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3))
        const [, options] = fetchMock.mock.calls[1]!
        expect(fetchMock.mock.calls[1]?.[0]).toBe(
            `/api/participant/registrations/${registrationId}/cancellation`,
        )
        expect(options).toMatchObject({
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
        })
        const headers = new Headers(options?.headers)
        expect(headers.get('x-participant-owner-id')).toBe(ownerUserId)
        expect(headers.get('Idempotency-Key')).toMatch(
            /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/,
        )
        expect(options?.body).toBeUndefined()
        expect(options?.signal).toBeUndefined()
        expect(fetchMock.mock.calls[2]?.[1]?.method).toBe('GET')
    })

    it.each([
        'not_required',
        'awaiting_reconciliation',
        'no_refund',
        'refund_pending',
        'refunded',
        'refund_failed',
    ] as const)('показывает финансовый ответ %s отдельно от принятой отмены', async (status) => {
        const result = accepted({ financial: { status, reason: null, payments: [], refunds: [] } })
        vi.stubGlobal(
            'fetch',
            vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(Response.json({ registration: seat() }))
                .mockResolvedValueOnce(Response.json(result))
                .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(result) })),
        )
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        await expect.element(dialog.getByText(text.outcomes[status])).toBeVisible()
        await expect.element(dialog.getByText(previewText.provisional)).not.toBeInTheDocument()
    })

    it.each(['после 15 минут', 'после переноса ближе'] as const)(
        'показывает отказ cancellation_closed %s и новую дату вместо прогноза',
        async (scenario) => {
            const updated = seat()
            updated.event.startsAt =
                scenario === 'после 15 минут' ? '2030-01-15T12:00:00Z' : '2026-12-01T10:05:00Z'
            updated.actions.cancel = {
                ...updated.actions.cancel,
                allowed: false,
                reason: 'cancellation_closed',
                financialConsequence: null,
            }
            const fetchMock = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(Response.json({ registration: seat() }))
                .mockResolvedValueOnce(
                    Response.json(
                        {
                            error: {
                                code: 'cancellation_closed',
                                message: 'private server text',
                                details: {},
                                requestId: 'cancel-closed',
                            },
                        },
                        { status: 409 },
                    ),
                )
                .mockResolvedValueOnce(Response.json({ registration: updated }))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(view(locale))
            const dialog = await confirm(screen)
            await expect.element(dialog.getByText(text.rejected)).toBeVisible()
            await expect
                .element(dialog.getByText(labels.actions.cancelReasons.cancellation_closed))
                .toBeVisible()
            await expect.element(dialog.getByText('cancel-closed', { exact: false })).toBeVisible()
            await expect.element(dialog.getByText(text.accepted)).not.toBeInTheDocument()
            await expect
                .element(dialog.getByText(previewText.outcomes.full_refund))
                .not.toBeInTheDocument()
            await vi.waitFor(() =>
                expect(dialog.element().querySelector('time')?.dateTime).toBe(
                    updated.event.startsAt,
                ),
            )
            expect(dialog.element().textContent).not.toContain('private server text')
            expect(
                fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST'),
            ).toHaveLength(1)
        },
    )

    it('заменяет прогноз полным ответом с изменившимся решением и датой при открытом диалоге', async () => {
        const result = accepted({
            financial: {
                status: 'no_refund',
                reason: 'less_than_24_hours',
                payments: [],
                refunds: [],
            },
        })
        result.cancellation.startsAtAtCancellation = '2026-12-01T12:00:00Z'
        result.cancellation.refundWindow = 'less_than_24h'
        const updated = cancelledSeat(result)
        updated.event.startsAt = result.cancellation.startsAtAtCancellation
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(Response.json(result))
            .mockResolvedValueOnce(Response.json({ registration: updated }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.outcomes.no_refund)).toBeVisible()
        await expect
            .element(dialog.getByText(previewText.outcomes.full_refund))
            .not.toBeInTheDocument()
        await expect
            .element(
                dialog.getByText(
                    formatDateTime(
                        new Date(updated.event.startsAt),
                        locale,
                        updated.event.timezone,
                    ),
                ),
            )
            .toBeVisible()
    })

    it('блокирует повтор и сохраняет обработку при закрытии диалога во время POST', async () => {
        const pending = Promise.withResolvers<Response>()
        const result = accepted()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockReturnValueOnce(pending.promise)
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(result) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: previewText.open }).click()
        const dialog = screen.getByRole('dialog', { name: previewText.title })
        await dialog.getByRole('checkbox', { name: previewText.acknowledge }).click()
        const button = dialog
            .getByRole('button', { name: previewText.confirm })
            .element() as HTMLButtonElement
        button.click()
        button.click()
        await expect.element(dialog.getByText(text.submitting)).toBeVisible()
        await expect
            .element(dialog.getByRole('button', { name: previewText.confirm }))
            .not.toBeInTheDocument()
        await userEvent.keyboard('{Escape}')
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByText(text.submitting)).toBeVisible()
        expect(fetchMock).toHaveBeenCalledTimes(2)
        pending.resolve(Response.json(result))
        await expect.element(screen.getByText(text.accepted)).toBeVisible()
        await screen.getByRole('button', { name: text.close }).click()
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByText(text.accepted)).toBeVisible()
        expect(
            fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST'),
        ).toHaveLength(1)
    })

    it('сохраняет известный ответ после ошибки обновления и повторяет только GET', async () => {
        const result = accepted()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(Response.json(result))
            .mockRejectedValueOnce(new Error('offline'))
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(result) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.refreshFailed)).toBeVisible()
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        await dialog.getByRole('button', { name: labels.retryRead }).click()
        await expect.element(dialog.getByText(text.refreshFailed)).not.toBeInTheDocument()
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        expect(fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual([
            'GET',
            'POST',
            'GET',
            'GET',
        ])
    })

    it('не отправляет команду, когда общая защита останавливает подтверждение', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
        const runProtected = vi
            .fn<(_owner: string, operation: () => Promise<Response>) => Promise<Response | null>>()
            .mockImplementationOnce(async (_owner, operation) => operation())
            .mockResolvedValue(null)
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(
            <ParticipantSessionContext value={{ ownerUserId, runProtected }}>
                <CabinetCancellation registrationId={registrationId} locale={locale} />
            </ParticipantSessionContext>,
        )
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.unknown)).toBeVisible()
        expect(runProtected.mock.calls[1]?.[0]).toBe(ownerUserId)
        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('GET')
    })

    it.each(['network', '500', 'invalid', 'wrong-seat'] as const)(
        'сообщает неизвестный исход %s без ложного отказа и автоматического POST',
        async (failure) => {
            const fetchMock = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(Response.json({ registration: seat() }))

            if (failure === 'network') {
                fetchMock.mockRejectedValueOnce(new Error('offline'))
            }

            if (failure === '500') {
                fetchMock.mockResolvedValueOnce(new Response(null, { status: 500 }))
            }

            if (failure === 'invalid') {
                fetchMock.mockResolvedValueOnce(Response.json({ cancellation: {} }))
            }

            if (failure === 'wrong-seat') {
                const result = accepted()
                result.cancellation.registrationId = otherRegistrationId
                fetchMock.mockResolvedValueOnce(Response.json(result))
            }

            fetchMock.mockResolvedValueOnce(Response.json({ registration: seat() }))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(view(locale))
            const dialog = await confirm(screen)
            await expect.element(dialog.getByText(text.unknown)).toBeVisible()
            await expect.element(dialog.getByText(text.rejected)).not.toBeInTheDocument()
            await expect.element(dialog.getByText(text.accepted)).not.toBeInTheDocument()
            await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3))
            expect(
                fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST'),
            ).toHaveLength(1)
        },
    )

    it('повторяет неизвестную отмену только по кнопке с теми же ID и ключом', async () => {
        const result = accepted()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockRejectedValueOnce(new Error('response lost'))
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(Response.json(result))
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(result) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.unknown)).toBeVisible()
        await dialog.getByRole('button', { name: text.retryOperation }).click()
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        const posts = fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')
        expect(posts).toHaveLength(2)
        expect(posts[1]).toStrictEqual(posts[0])
        expect(sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
    })

    it('после reload восстанавливает уже отменённое место со скрытым новым действием без POST', async () => {
        const key = crypto.randomUUID()
        sessionStorage.setItem(
            cancellationOperationContextKey,
            JSON.stringify({
                ownerUserId,
                cancellations: [{ registrationId, key, pending: true, retryAt: null }],
            }),
        )
        const result = accepted()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValue(Response.json({ registration: cancelledSeat(result) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(
            <ParticipantSessionContext
                value={{ ownerUserId, runProtected: async (_owner, operation) => operation() }}
            >
                <CabinetPlace item={cancelledSeat(result)} locale={locale} />
            </ParticipantSessionContext>,
        )
        await screen.getByRole('button', { name: text.open }).click()
        const dialog = screen.getByRole('dialog', { name: previewText.title })
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        await expect.element(dialog.getByText(text.outcomes[result.financial.status])).toBeVisible()
        await expect
            .element(dialog.getByRole('button', { name: text.retryOperation }))
            .not.toBeInTheDocument()
        expect(fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual(['GET'])
        expect(sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
    })

    it('после reload ждёт GET перед доступным явным повтором исходного ключа', async () => {
        const key = crypto.randomUUID()
        sessionStorage.setItem(
            cancellationOperationContextKey,
            JSON.stringify({
                ownerUserId,
                cancellations: [{ registrationId, key, pending: true, retryAt: null }],
            }),
        )
        const read = Promise.withResolvers<Response>()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockReturnValueOnce(read.promise)
            .mockResolvedValueOnce(Response.json(accepted()))
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(accepted()) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: text.open }).click()
        const dialog = screen.getByRole('dialog', { name: previewText.title })
        await expect
            .element(dialog.getByRole('button', { name: text.retryOperation }))
            .toBeDisabled()
        expect(fetchMock).toHaveBeenCalledTimes(1)
        read.resolve(Response.json({ registration: seat() }))
        await expect
            .element(dialog.getByRole('button', { name: text.retryOperation }))
            .toBeEnabled()
        await dialog.getByRole('button', { name: text.retryOperation }).click()
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        expect(fetchMock.mock.calls[1]?.[1]?.headers).toStrictEqual({
            'Idempotency-Key': key,
            'x-participant-owner-id': ownerUserId,
        })
    })

    it('предупреждает о storage до подтверждения и оставляет явный повтор в памяти', async () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation((name) => {
            if (name.startsWith(cancellationOperationContextKey)) {
                throw new Error('storage unavailable')
            }
        })
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockRejectedValueOnce(new Error('response lost'))
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(Response.json(accepted()))
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(accepted()) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: previewText.open }).click()
        const dialog = screen.getByRole('dialog', { name: previewText.title })
        await expect.element(dialog.getByText(text.storageUnavailable)).toBeVisible()
        expect(fetchMock.mock.calls.map(([, options]) => options?.method)).toStrictEqual(['GET'])
        await dialog.getByRole('checkbox', { name: previewText.acknowledge }).click()
        await dialog.getByRole('button', { name: previewText.confirm }).click()
        await expect.element(dialog.getByText(text.unknown)).toBeVisible()
        await dialog.getByRole('button', { name: text.retryOperation }).click()
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        const posts = fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')
        expect(posts[1]).toStrictEqual(posts[0])
    })

    it('объясняет конфликт ключа, обновляет GET и не предлагает новую команду', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(
                Response.json(
                    {
                        error: {
                            code: 'idempotency_key_conflict',
                            requestId: 'EH-REQ-123456789012345678901234',
                        },
                    },
                    { status: 409 },
                ),
            )
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect.element(dialog.getByText(text.keyConflict)).toBeVisible()
        await expect
            .element(dialog.getByRole('button', { name: text.retryOperation }))
            .not.toBeInTheDocument()
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(3))
        expect(sessionStorage.getItem(cancellationOperationContextKey)).toBeNull()
    })

    it('после срока 429 включает кнопку без запроса и повторяет только явно', async () => {
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockResolvedValueOnce(
                Response.json(
                    { error: { code: 'rate_limited' } },
                    { status: 429, headers: { 'Retry-After': '1' } },
                ),
            )
            .mockResolvedValueOnce(Response.json(accepted()))
            .mockResolvedValueOnce(Response.json({ registration: cancelledSeat(accepted()) }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        const dialog = await confirm(screen)
        await expect
            .element(dialog.getByRole('button', { name: text.retryOperation }))
            .toBeEnabled()
        expect(fetchMock).toHaveBeenCalledTimes(2)
        await dialog.getByRole('button', { name: text.retryOperation }).click()
        await expect.element(dialog.getByText(text.accepted)).toBeVisible()
        expect(fetchMock.mock.calls[2]?.[1]?.headers).toStrictEqual(
            fetchMock.mock.calls[1]?.[1]?.headers,
        )
    })

    it.each(['header', 'details'] as const)(
        'показывает срок 429 из %s и блокирует повторные запросы',
        async (source) => {
            const fetchMock = vi
                .fn<typeof fetch>()
                .mockResolvedValueOnce(Response.json({ registration: seat() }))
                .mockResolvedValueOnce(
                    Response.json(
                        { error: { code: 'rate_limited', details: { retry_after: 30 } } },
                        {
                            status: 429,
                            headers: source === 'header' ? { 'Retry-After': '60' } : {},
                        },
                    ),
                )
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(view(locale))
            const dialog = await confirm(screen)
            await expect.element(dialog.getByText(text.rateLimited)).toBeVisible()
            await expect
                .element(dialog.getByRole('button', { name: text.retryOperation }))
                .toBeDisabled()
            await expect
                .element(dialog.getByRole('button', { name: labels.retryRead }))
                .toBeDisabled()
            await expect.element(dialog.getByText(text.retryAfter, { exact: false })).toBeVisible()
            expect(fetchMock).toHaveBeenCalledTimes(2)
            expect(sessionStorage.getItem(cancellationOperationContextKey)).not.toBeNull()
        },
    )
})

describe.each(['ru', 'en'] as const)('Прогноз отмены: %s', (locale) => {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationPreview

    it('при открытии выполняет защищённый GET выбранного места и ждёт свежего preview', async () => {
        const pending = Promise.withResolvers<Response>()
        const fetchMock = vi.fn<typeof fetch>().mockReturnValue(pending.promise)
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        expect(fetchMock).not.toHaveBeenCalled()
        await screen.getByRole('button', { name: text.open }).click()
        const dialog = screen.getByRole('dialog', { name: text.title })
        await expect.element(dialog.getByText(text.loading)).toBeVisible()
        await expect.element(dialog.getByRole('checkbox')).not.toBeInTheDocument()
        await expect
            .element(dialog.getByRole('button', { name: text.confirm }))
            .not.toBeInTheDocument()
        expect(fetchMock).toHaveBeenCalledExactlyOnceWith(
            `/api/participant/registrations/${registrationId}?locale=${locale}`,
            expect.objectContaining({
                method: 'GET',
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'x-participant-owner-id': ownerUserId },
            }),
        )
        pending.resolve(Response.json({ registration: seat() }))
        await expect
            .element(dialog.getByText('Selected participant', { exact: true }))
            .toBeVisible()
        await expect.element(dialog.getByText('selected@example.test')).toBeVisible()
        await expect.element(dialog.getByText('Fresh event')).toBeVisible()
        await expect.element(dialog.getByText(text.payer)).toBeVisible()
        await expect.element(dialog.getByText(text.provisional)).toBeVisible()
        await expect.element(dialog.getByRole('button', { name: text.confirm })).toBeDisabled()
        expect(dialog.element().textContent).toContain(
            formatDateTime(new Date(seat().event.startsAt), locale, 'Asia/Tokyo'),
        )
        expect(dialog.element().textContent).toContain(
            formatDateTime(new Date(seat().actions.cancel.cutoffAt), locale, 'Asia/Tokyo'),
        )
    })

    it.each(['not_required', 'full_refund', 'no_refund', 'awaiting_reconciliation'] as const)(
        'показывает только серверный исход %s и требует отдельного ознакомления без POST',
        async (status) => {
            const item = seat()
            item.actions.cancel.financialConsequence = consequence(status)
            const fetchMock = vi
                .fn<typeof fetch>()
                .mockResolvedValue(Response.json({ registration: item }))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(view(locale))
            await screen.getByRole('button', { name: text.open }).click()
            const dialog = screen.getByRole('dialog', { name: text.title })
            await expect.element(dialog.getByText(text.outcomes[status])).toBeVisible()
            await expect.element(dialog.getByText(text.release)).toBeVisible()
            const acknowledgement = dialog.getByRole('checkbox', { name: text.acknowledge })
            await expect.element(acknowledgement).not.toBeChecked()
            await acknowledgement.click()
            await expect.element(acknowledgement).toBeChecked()
            await expect.element(dialog.getByRole('button', { name: text.confirm })).toBeEnabled()

            expect(
                dialog
                    .element()
                    .textContent?.includes(
                        eventPrice({ amountMinor: 12_345, currency: 'RUB' }, locale),
                    ),
            ).toBe(status === 'full_refund')
            expect(dialog.element().textContent).not.toContain(eventPrice(item, locale))
            await dialog.getByRole('button', { name: text.keep }).click()
            await expect.element(dialog).not.toBeInTheDocument()
            expect(fetchMock).toHaveBeenCalledTimes(1)
        },
    )

    it('сохраняет точную сумму доли выше MAX_SAFE_INTEGER', async () => {
        const item = seat()
        item.actions.cancel.financialConsequence = {
            ...consequence('full_refund'),
            amountMinor: '900719925474099301',
        }
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockResolvedValue(Response.json({ registration: item })),
        )
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: text.open }).click()
        await expect
            .element(
                screen.getByText(
                    eventPrice({ amountMinor: '900719925474099301', currency: 'RUB' }, locale),
                ),
            )
            .toBeVisible()
    })

    it.each(['cancelled', 'expired', 'cancellation_closed'] as const)(
        'блокирует подтверждение по свежей причине %s',
        async (reason) => {
            const item = seat()
            item.actions.cancel = {
                ...item.actions.cancel,
                allowed: false,
                reason,
                financialConsequence: null,
            }
            vi.stubGlobal(
                'fetch',
                vi.fn<typeof fetch>().mockResolvedValue(Response.json({ registration: item })),
            )
            const screen = await render(view(locale))
            await screen.getByRole('button', { name: text.open }).click()
            const dialog = screen.getByRole('dialog', { name: text.title })
            await expect
                .element(dialog.getByText(labels.actions.cancelReasons[reason]))
                .toBeVisible()
            await expect.element(dialog.getByRole('checkbox')).not.toBeInTheDocument()
            await expect
                .element(dialog.getByRole('region', { name: text.forecast }))
                .not.toBeInTheDocument()
            await expect.element(dialog.getByRole('button', { name: text.confirm })).toBeDisabled()
        },
    )

    it('не разрешает ознакомление при отсутствующем серверном прогнозе', async () => {
        const item = seat()
        item.actions.cancel.financialConsequence = null
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockResolvedValue(Response.json({ registration: item })),
        )
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: text.open }).click()
        const dialog = screen.getByRole('dialog', { name: text.title })
        await expect.element(dialog.getByRole('alert')).toHaveTextContent(text.missing)
        await expect.element(dialog.getByRole('checkbox')).not.toBeInTheDocument()
    })

    it.each(['network', '500', 'invalid', 'wrong-seat'] as const)(
        'показывает ошибку %s и повторяет только GET',
        async (failure) => {
            const fetchMock = vi.fn<typeof fetch>()

            if (failure === 'network') {
                fetchMock.mockRejectedValueOnce(new Error('offline'))
            }

            if (failure === '500') {
                fetchMock.mockResolvedValueOnce(new Response(null, { status: 500 }))
            }

            if (failure === 'invalid') {
                fetchMock.mockResolvedValueOnce(Response.json({ registration: {} }))
            }

            if (failure === 'wrong-seat') {
                fetchMock.mockResolvedValueOnce(
                    Response.json({ registration: seat({ registrationId: otherRegistrationId }) }),
                )
            }

            fetchMock.mockResolvedValueOnce(Response.json({ registration: seat() }))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(view(locale))
            await screen.getByRole('button', { name: text.open }).click()
            const dialog = screen.getByRole('dialog', { name: text.title })
            await expect.element(dialog.getByRole('alert')).toHaveTextContent(text.failed)
            await expect.element(dialog.getByRole('checkbox')).not.toBeInTheDocument()
            expect(dialog.element().textContent).not.toContain('selected@example.test')
            expect(fetchMock).toHaveBeenCalledTimes(1)
            await dialog.getByRole('button', { name: labels.retryRead }).click()
            await expect.element(dialog.getByText(text.outcomes.full_refund)).toBeVisible()
            expect(fetchMock).toHaveBeenCalledTimes(2)
            expect(fetchMock.mock.calls.every(([, options]) => options?.method === 'GET')).toBe(
                true,
            )
        },
    )

    it('показывает одинаковую недоступность для контрактного 404 без данных места', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn<typeof fetch>().mockResolvedValue(
                Response.json(
                    {
                        error: {
                            code: 'registration_not_found',
                            message: 'Unavailable',
                            details: {},
                            requestId: 'preview-404',
                        },
                    },
                    { status: 404 },
                ),
            ),
        )
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: text.open }).click()
        const dialog = screen.getByRole('dialog', { name: text.title })
        await expect.element(dialog.getByText(labels.unavailable)).toBeVisible()
        await expect.element(dialog.getByRole('checkbox')).not.toBeInTheDocument()
    })

    it('при закрытии отменяет чтение и заново получает прогноз без сохранённого согласия', async () => {
        const first = Promise.withResolvers<Response>()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockReturnValueOnce(first.promise)
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByText(text.loading)).toBeVisible()
        await userEvent.keyboard('{Escape}')
        await expect.element(screen.getByRole('dialog')).not.toBeInTheDocument()
        expect(fetchMock.mock.calls[0]?.[1]?.signal?.aborted).toBe(true)
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByText(text.outcomes.full_refund)).toBeVisible()
        const old = seat()
        old.actions.cancel.financialConsequence = consequence('no_refund')
        first.resolve(Response.json({ registration: old }))
        await expect.element(screen.getByText(text.outcomes.full_refund)).toBeVisible()
        await screen.getByRole('checkbox', { name: text.acknowledge }).click()
        await screen.getByRole('button', { name: text.keep }).click()
        fetchMock.mockResolvedValueOnce(Response.json({ registration: old }))
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByText(text.outcomes.no_refund)).toBeVisible()
        await expect.element(screen.getByRole('checkbox')).not.toBeChecked()
        expect(fetchMock).toHaveBeenCalledTimes(3)
    })

    it('не выполняет чтение после остановки защищённой операции', async () => {
        const fetchMock = vi.fn<typeof fetch>()
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(
            <ParticipantSessionContext value={{ ownerUserId, runProtected: async () => null }}>
                <CabinetCancellation registrationId={registrationId} locale={locale} />
            </ParticipantSessionContext>,
        )
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(text.failed)
        expect(fetchMock).not.toHaveBeenCalled()
    })

    it('при смене владельца скрывает прежний прогноз и требует нового чтения и ознакомления', async () => {
        const next = Promise.withResolvers<Response>()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValueOnce(Response.json({ registration: seat() }))
            .mockReturnValueOnce(next.promise)
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(view(locale))
        await screen.getByRole('button', { name: text.open }).click()
        await expect.element(screen.getByText(text.outcomes.full_refund)).toBeVisible()
        await screen.getByRole('checkbox', { name: text.acknowledge }).click()
        await screen.rerender(view(locale, otherRegistrationId))
        const dialog = screen.getByRole('dialog', { name: text.title })
        await expect.element(dialog.getByText(text.loading)).toBeVisible()
        expect(dialog.element().textContent).not.toContain('selected@example.test')
        const updated = seat({
            participant: { name: 'Updated participant', email: 'updated@example.test' },
        })
        next.resolve(Response.json({ registration: updated }))
        await expect.element(dialog.getByText('updated@example.test')).toBeVisible()
        await expect
            .element(dialog.getByRole('checkbox', { name: text.acknowledge }))
            .not.toBeChecked()
        expect(fetchMock).toHaveBeenLastCalledWith(
            `/api/participant/registrations/${registrationId}?locale=${locale}`,
            expect.objectContaining({
                method: 'GET',
                headers: { 'x-participant-owner-id': otherRegistrationId },
            }),
        )
    })

    it('из группы перечитывает только выбранного участника, без запроса всей группы', async () => {
        const item = seat()
        const other = seat({
            registrationId: otherRegistrationId,
            participant: { name: 'Other participant', email: 'other@example.test' },
        })
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValue(Response.json({ registration: other }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(
            <ParticipantSessionContext
                value={{ ownerUserId, runProtected: async (_owner, operation) => operation() }}
            >
                <CabinetGroup
                    locale={locale}
                    group={{
                        groupId,
                        eventId: item.eventId,
                        isGroupAuthor: true,
                        event: item.event,
                        amountMinor: 199_998,
                        currency: 'RUB',
                        holdExpiresAt: null,
                        seats: [item, other],
                    }}
                />
            </ParticipantSessionContext>,
        )
        await screen
            .getByRole('article', { name: 'Other participant' })
            .getByRole('button', { name: text.open })
            .click()
        const dialog = screen.getByRole('dialog', { name: text.title })
        await expect.element(dialog.getByText('other@example.test')).toBeVisible()
        expect(dialog.element().textContent).not.toContain('selected@example.test')
        expect(fetchMock).toHaveBeenCalledExactlyOnceWith(
            `/api/participant/registrations/${otherRegistrationId}?locale=${locale}`,
            expect.objectContaining({ method: 'GET' }),
        )
    })

    it('скрывает открытие при запрете и показывает прогноз на странице собственного места', async () => {
        const item = seat()
        const forbidden = seat()
        forbidden.actions.cancel.allowed = false
        forbidden.actions.cancel.reason = 'cancelled'
        const screen = await render(<CabinetPlace item={forbidden} locale={locale} />)
        await expect
            .element(screen.getByRole('button', { name: text.open }))
            .not.toBeInTheDocument()
        const fetchMock = vi
            .fn<typeof fetch>()
            .mockResolvedValue(Response.json({ registration: item }))
        vi.stubGlobal('fetch', fetchMock)
        await screen.rerender(
            <ParticipantSessionContext
                value={{ ownerUserId, runProtected: async (_owner, operation) => operation() }}
            >
                <CabinetPlace item={item} locale={locale} />
            </ParticipantSessionContext>,
        )
        await screen.getByRole('button', { name: text.open }).click()
        await expect
            .element(screen.getByRole('dialog').getByText(text.outcomes.full_refund))
            .toBeVisible()
        expect(fetchMock).toHaveBeenCalledTimes(1)
    })
})

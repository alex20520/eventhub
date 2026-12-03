import type { CancellationPayment, CancellationRefund, MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zMyRegistrationResponse } from '@repo/api/schemas'
import { describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'

function seat(overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return zMyRegistrationResponse.parse({
        registration: {
            registrationId,
            groupId,
            eventId: 'cabinet-event',
            isGroupAuthor: false,
            participant: { name: 'Собственный участник', email: 'member@example.test' },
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
        },
    }).registration
}

function payment(overrides: Partial<CancellationPayment> = {}): CancellationPayment {
    return {
        paymentId: '019b1000-0000-7000-8000-000000000010',
        amountMinor: 12_500,
        currency: 'RUB',
        status: 'uncertain',
        capturedAt: null,
        accountedAt: null,
        signedSuccessReceivedAt: null,
        reviewStatus: 'open',
        ...overrides,
    }
}

function refund(overrides: Partial<CancellationRefund> = {}): CancellationRefund {
    return {
        refundId: '019b1000-0000-7000-8000-000000000011',
        paymentId: payment().paymentId,
        amountMinor: 12_500,
        currency: 'RUB',
        reason: 'late_capture_unrestored',
        status: 'reserved',
        ...overrides,
    }
}

function interactivePlace(item?: MyRegistrationItem, locale: Locale = 'ru', owner = ownerUserId) {
    return (
        <ParticipantSessionContext
            value={{ ownerUserId: owner, runProtected: async (_owner, operation) => operation() }}
        >
            <CabinetDetailReader
                kind="place"
                initialData={item === undefined ? undefined : { registration: item }}
                locale={locale}
                resourceId={registrationId}
            />
        </ParticipantSessionContext>
    )
}

describe.each(['ru', 'en'] as const)('Детали места: %s', (locale) => {
    const labels = getMessages(locale)

    it('показывает бесплатное подтверждение без платежа, срока и кнопки оплаты', async () => {
        const screen = await render(
            <ParticipantSessionContext
                value={{ ownerUserId, runProtected: async (_owner, operation) => operation() }}
            >
                <CabinetPlace item={seat()} locale={locale} />
            </ParticipantSessionContext>,
        )
        await expect
            .element(screen.getByRole('region', { name: labels.status.place }))
            .toHaveTextContent(`${labels.status.place}${labels.status.states.placeConfirmed}`)
        await expect
            .element(screen.getByRole('region', { name: labels.status.payment }))
            .toMatchTextContent(labels.cabinet.place.paymentNotRequired)
        await expect.element(screen.getByText(labels.booking.free, { exact: true })).toBeVisible()
        await expect
            .element(screen.getByRole('region', { name: labels.cabinet.place.refund }))
            .toMatchTextContent(labels.cabinet.place.refundUnknown)
        await expect
            .element(screen.getByRole('button', { name: labels.cabinet.cancellationPreview.open }))
            .toBeVisible()
        expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
        expect(screen.container.textContent).not.toContain(
            labels.status.details.holdUntil.split('{time}')[0],
        )
    })

    it('отделяет ожидание оплаты от неизвестного денежного результата', async () => {
        const item = seat({
            status: 'pending_payment',
            amountMinor: 12_500,
            currency: 'RUB',
            holdExpiresAt: '2099-12-01T10:15:00Z',
        })
        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        await expect
            .element(screen.getByRole('region', { name: labels.status.place }))
            .toMatchTextContent(labels.status.states.bookingPending)
        await expect
            .element(screen.getByRole('region', { name: labels.status.payment }))
            .toMatchTextContent(labels.cabinet.place.paymentUnknown)
        expect(screen.container.textContent).toContain('2099')
        await expect
            .element(screen.getByText(labels.status.states.paymentPaid, { exact: true }))
            .not.toBeInTheDocument()
    })

    it.each(['created', 'uncertain', 'pending'] as const)(
        'показывает обработку попытки %s без подтверждения места',
        async (status) => {
            const screen = await render(
                <CabinetPlace
                    item={seat({
                        status: 'pending_payment',
                        amountMinor: 12_500,
                        currency: 'RUB',
                        payment: [payment({ status })],
                    })}
                    locale={locale}
                />,
            )
            await expect
                .element(screen.getByRole('region', { name: labels.status.payment }))
                .toMatchTextContent(labels.status.states.bookingProcessing)
            await expect
                .element(screen.getByRole('region', { name: labels.status.payment }))
                .toMatchTextContent(labels.cabinet.place.reconciliation)
            await expect
                .element(screen.getByRole('region', { name: labels.status.place }))
                .toMatchTextContent(labels.status.states.bookingPending)
            await expect
                .element(screen.getByText(labels.status.states.placeConfirmed, { exact: true }))
                .not.toBeInTheDocument()
        },
    )

    it('не выводит отсутствие платежа или возврата из null при сверке', async () => {
        const item = seat({
            status: 'cancelled',
            amountMinor: 12_500,
            currency: 'RUB',
            financial: {
                status: 'awaiting_reconciliation',
                reason: null,
                payments: [],
                refunds: [],
            },
        })
        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        await expect
            .element(screen.getByRole('region', { name: labels.status.payment }))
            .toMatchTextContent(labels.cabinet.place.reconciliation)
        await expect
            .element(screen.getByRole('region', { name: labels.cabinet.place.refund }))
            .toMatchTextContent(labels.cabinet.place.reconciliation)
        await expect
            .element(screen.getByText(labels.cabinet.place.refundNotRequired))
            .not.toBeInTheDocument()
        await expect
            .element(screen.getByText(labels.cabinet.place.paymentNotRequired))
            .not.toBeInTheDocument()
    })

    it.each(['confirmed', 'expired'] as const)(
        'показывает поздний серверный результат %s через GET без новой заявки',
        async (status) => {
            const refunds = status === 'expired' ? [refund()] : null
            const late = seat({
                status,
                amountMinor: 12_500,
                currency: 'RUB',
                payment: [
                    payment({
                        status: 'succeeded',
                        reviewStatus: refunds === null ? 'not_required' : 'refund_pending',
                    }),
                ],
                refund: refunds,
            })
            const fetchMock = vi.fn().mockResolvedValue(Response.json({ registration: late }))
            vi.stubGlobal('fetch', fetchMock)
            const screen = await render(
                interactivePlace(
                    seat({ status: 'expired', amountMinor: 12_500, currency: 'RUB' }),
                    locale,
                ),
            )
            await expect
                .element(screen.getByRole('region', { name: labels.status.place }))
                .toMatchTextContent(labels.status.states.bookingExpired)
            await screen
                .getByRole('button', { name: labels.cabinet.place.refresh, exact: true })
                .click()
            await expect
                .element(screen.getByRole('region', { name: labels.status.payment }))
                .toMatchTextContent(labels.status.states.paymentPaid)
            const finalSeat =
                status === 'confirmed'
                    ? labels.status.states.placeConfirmed
                    : labels.status.states.bookingExpired
            await expect
                .element(screen.getByRole('region', { name: labels.status.place }))
                .toMatchTextContent(finalSeat)

            const refundLabel =
                status === 'expired'
                    ? labels.status.states.paymentRefundPending
                    : labels.cabinet.place.refundUnknown
            await expect
                .element(screen.getByRole('region', { name: labels.cabinet.place.refund }))
                .toMatchTextContent(refundLabel)

            await expect
                .element(screen.getByText(labels.cabinet.place.updated, { exact: true }))
                .toBeInTheDocument()
            expect(fetchMock).toHaveBeenCalledTimes(1)
            expect(fetchMock).toHaveBeenCalledWith(
                `/api/participant/registrations/${registrationId}?locale=${locale}`,
                expect.objectContaining({
                    method: 'GET',
                    cache: 'no-store',
                    credentials: 'same-origin',
                    headers: { 'x-participant-owner-id': ownerUserId },
                }),
            )
        },
    )

    it.each(['reserved', 'uncertain', 'succeeded', 'failed'] as const)(
        'сохраняет отмену при результате возврата %s',
        async (status) => {
            const screen = await render(
                <CabinetPlace
                    item={seat({
                        status: 'cancelled',
                        amountMinor: 12_500,
                        currency: 'RUB',
                        payment: [payment({ status: 'succeeded', reviewStatus: 'refund_pending' })],
                        refund: [refund({ status })],
                    })}
                    locale={locale}
                />,
            )
            const text = {
                failed: labels.cabinet.place.refundFailed,
                succeeded: labels.status.states.paymentRefunded,
                reserved: labels.status.states.paymentRefundPending,
                uncertain: labels.status.states.paymentRefundPending,
            }[status]
            await expect
                .element(screen.getByRole('region', { name: labels.cabinet.place.refund }))
                .toMatchTextContent(text)
            await expect
                .element(screen.getByRole('region', { name: labels.cabinet.place.refund }))
                .toMatchTextContent(eventPrice(refund(), locale).replaceAll('\u00A0', ' '))
            await expect
                .element(screen.getByRole('region', { name: labels.cabinet.place.refund }))
                .toMatchTextContent(labels.cabinet.place.refundPayer)
            await expect
                .element(screen.getByRole('region', { name: labels.status.place }))
                .toMatchTextContent(labels.status.states.bookingCancelled)
            await expect
                .element(screen.getByText(labels.status.states.placeConfirmed, { exact: true }))
                .not.toBeInTheDocument()
        },
    )
})

describe('Чтение одного места', () => {
    const labels = getMessages('ru').cabinet

    it('читает только собственное место без запроса группы и общей платёжной ссылки', async () => {
        const fetchMock = vi.fn().mockResolvedValue(Response.json({ registration: seat() }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(interactivePlace(seat()))
        await screen.getByRole('button', { name: labels.place.refresh, exact: true }).click()
        await expect.element(screen.getByText('member@example.test', { exact: true })).toBeVisible()
        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(String(fetchMock.mock.calls[0]?.[0])).not.toContain('registration-groups')
        expect(screen.container.querySelector('a[href*="registration-groups"]')).toBeNull()
        expect(screen.container.textContent).not.toContain(groupId)
    })

    it('сохраняет отменённое место и ошибку возврата при неудачном перечитывании', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(null, { status: 503 })))
        const item = seat({
            status: 'cancelled',
            financial: { status: 'refund_failed', reason: null, payments: [], refunds: [] },
        })
        const screen = await render(interactivePlace(item))
        await screen.getByRole('button', { name: labels.place.refresh, exact: true }).click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.refreshFailed)
        await expect
            .element(screen.getByRole('region', { name: getMessages('ru').status.place }))
            .toMatchTextContent(getMessages('ru').status.states.bookingCancelled)
        await expect
            .element(screen.getByRole('region', { name: labels.place.refund }))
            .toMatchTextContent(labels.place.refundFailed)
    })

    it('показывает первую ошибку без ложного пустого места и восстанавливается чтением', async () => {
        const fetchMock = vi.fn().mockResolvedValue(Response.json({ registration: seat() }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(interactivePlace())
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.failed)
        await screen.getByRole('button', { name: labels.place.refresh, exact: true }).click()
        await expect.element(screen.getByText('member@example.test', { exact: true })).toBeVisible()
        await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
    })

    it.each([null, 'unavailable', 'mismatched-id'])(
        'не заменяет данные повреждённым или чужим ответом %s',
        async (kind) => {
            const result =
                kind === 'mismatched-id'
                    ? { registration: seat({ registrationId: groupId }) }
                    : kind
            vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json(result)))
            const screen = await render(interactivePlace(seat()))
            await screen.getByRole('button', { name: labels.place.refresh, exact: true }).click()
            await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.refreshFailed)
            await expect
                .element(screen.getByText('member@example.test', { exact: true }))
                .toBeVisible()
        },
    )

    it('убирает прежние данные после контрактного 404', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn().mockResolvedValue(
                Response.json(
                    {
                        error: {
                            code: 'registration_not_found',
                            message: 'SECRET',
                            details: {},
                            requestId: 'EH-REQ-000000000000000000000001',
                        },
                    },
                    { status: 404 },
                ),
            ),
        )
        const screen = await render(interactivePlace(seat()))
        await screen.getByRole('button', { name: labels.place.refresh, exact: true }).click()
        await expect.element(screen.getByText(labels.unavailable, { exact: true })).toBeVisible()
        await expect
            .element(screen.getByText('member@example.test', { exact: true }))
            .not.toBeInTheDocument()
        expect(screen.container.textContent).not.toContain('SECRET')
    })

    it('не возвращает старое место после смены владельца во время GET', async () => {
        let finish: (value: Response) => void = () => undefined
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Promise<Response>((resolve) => {
                        finish = resolve
                    }),
            ),
        )
        const screen = await render(interactivePlace(seat()))
        await screen.getByRole('button', { name: labels.place.refresh, exact: true }).click()
        await screen.rerender(
            interactivePlace(
                seat({ participant: { name: 'Другой участник', email: 'other@example.test' } }),
                'ru',
                groupId,
            ),
        )
        finish(Response.json({ registration: seat() }))
        await expect.element(screen.getByText('other@example.test', { exact: true })).toBeVisible()
        await expect
            .element(screen.getByText('member@example.test', { exact: true }))
            .not.toBeInTheDocument()
    })
})

describe.each(['ru', 'en'] as const)('Актуальное событие в деталях места: %s', (locale) => {
    const labels = getMessages(locale)

    it.each([
        ['Europe/Moscow', '11', '02:30', '2:30'],
        ['Asia/Kamchatka', '11', '11:30', '11:30'],
        ['America/New_York', '10', '18:30', '6:30'],
    ])(
        'показывает начало в поясе %s без выдуманного окончания',
        async (timezone, day, ruHour, enHour) => {
            const event = {
                ...seat().event,
                title: 'Русский заголовок из fallback API',
                startsAt: '2099-12-10T23:30:00Z',
                timezone,
                url: 'https://untrusted.example.test/other-event',
            }
            const screen = await render(<CabinetPlace item={seat({ event })} locale={locale} />)
            const section = screen.getByRole('region', {
                name: labels.cabinet.eventDetails.title,
                exact: true,
            })
            await expect.element(section.getByRole('heading', { name: event.title })).toBeVisible()
            await expect.element(section.getByText(timezone, { exact: true })).toBeVisible()
            await expect
                .element(section.getByText(labels.cabinet.eventDetails.endsAt, { exact: true }))
                .not.toBeInTheDocument()
            const times = screen.container.querySelectorAll('time')
            expect(times).toHaveLength(1)
            expect(times[0]?.getAttribute('datetime')).toBe(event.startsAt)
            const dateText = locale === 'ru' ? `${day} декабря 2099` : `December ${day}, 2099`
            expect(times[0]?.textContent).toContain(dateText)
            expect(times[0]?.textContent).toContain(locale === 'ru' ? ruHour : enHour)
            await expect
                .element(section.getByRole('link', { name: labels.cabinet.openEvent }))
                .toHaveAttribute('href', `/${locale}/events/cabinet-event`)
            expect(screen.container.querySelector('a[href*="untrusted"]')).toBeNull()
        },
    )

    it('показывает окончание и смещение каждой даты на переходе летнего времени', async () => {
        const event = {
            ...seat().event,
            startsAt: '2027-03-14T06:30:00Z',
            endsAt: '2027-03-14T07:30:00Z',
            timezone: 'America/New_York',
        }
        const screen = await render(<CabinetPlace item={seat({ event })} locale={locale} />)
        const times = screen.container.querySelectorAll('time')
        expect(times).toHaveLength(2)
        expect(times[0]?.textContent).toContain(locale === 'ru' ? '01:30' : '1:30')
        expect(times[1]?.textContent).toContain(locale === 'ru' ? '03:30' : '3:30')
        expect(times[1]?.getAttribute('datetime')).toBe(event.endsAt)
        expect(times[0]?.parentElement?.textContent).toContain('UTC-5')
        expect(times[1]?.parentElement?.textContent).toContain('UTC-4')
        await expect
            .element(screen.getByText(labels.cabinet.eventDetails.endsAt, { exact: true }))
            .toBeVisible()
    })

    it.each(['confirmed', 'pending_payment', 'cancelled', 'expired'] as const)(
        'сохраняет снятое событие и ссылку при статусе места %s',
        async (status) => {
            const item = seat({ status, event: { ...seat().event, published: false } })
            const screen = await render(<CabinetPlace item={item} locale={locale} />)
            await expect
                .element(screen.getByText(labels.event.unpublished, { exact: true }))
                .toBeVisible()
            await expect
                .element(
                    screen.getByText(labels.cabinet.eventDetails.unpublishedText, { exact: true }),
                )
                .toBeVisible()
            await expect
                .element(screen.getByRole('link', { name: labels.cabinet.openEvent }))
                .toHaveAttribute('href', `/${locale}/events/cabinet-event`)
            await expect
                .element(screen.getByText(item.participant.email, { exact: true }))
                .toBeVisible()
            const state = {
                confirmed: labels.status.states.placeConfirmed,
                pending_payment: labels.status.states.bookingPending,
                cancelled: labels.status.states.bookingCancelled,
                expired: labels.status.states.bookingExpired,
            }[status]
            await expect
                .element(screen.getByRole('region', { name: labels.status.place, exact: true }))
                .toMatchTextContent(state)
            await expect
                .element(screen.getByRole('region', { name: labels.status.payment, exact: true }))
                .toMatchTextContent(labels.cabinet.place.paymentNotRequired)
        },
    )

    it('обновляет название, даты, пояс и публикацию из свежего ответа места', async () => {
        const current = seat({
            event: {
                ...seat().event,
                title: 'Актуальное название API',
                startsAt: '2099-12-10T23:30:00Z',
                endsAt: '2099-12-11T00:30:00Z',
                timezone: 'Asia/Kamchatka',
                published: false,
            },
        })
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(Response.json({ registration: current })))
        const screen = await render(interactivePlace(seat(), locale))
        await screen
            .getByRole('button', { name: labels.cabinet.place.refresh, exact: true })
            .click()
        await expect
            .element(screen.getByRole('heading', { name: current.event.title }))
            .toBeVisible()
        await expect.element(screen.getByText('Asia/Kamchatka', { exact: true })).toBeVisible()
        await expect
            .element(screen.getByText(labels.event.unpublished, { exact: true }))
            .toBeVisible()
        expect(screen.container.querySelectorAll('time')).toHaveLength(2)
        expect(screen.container.querySelector('time')?.getAttribute('datetime')).toBe(
            current.event.startsAt,
        )
    })
})

import type { MyRegistrationItem, MyRegistrationReschedule } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zCabinetEventsResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { beforeEach, describe, expect, it, vi } from 'vitest'

import { getMessages } from '#/i18n/messages'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { render, TestQuerySnapshot, testSession } from '#/tests/participant-query-harness'
import { CabinetDetailReader } from '@/[locale]/(private)/cabinet/_components/cabinet-detail-reader'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const firstMove: MyRegistrationReschedule = {
    oldStartsAt: '2027-03-14T01:30:00-05:00',
    newStartsAt: '2027-03-14T12:30:00+03:00',
    oldTimezone: 'America/New_York',
    newTimezone: 'Europe/Moscow',
}
const nextMove: MyRegistrationReschedule = {
    oldStartsAt: firstMove.newStartsAt,
    newStartsAt: '2027-03-15T00:30:00+12:00',
    oldTimezone: firstMove.newTimezone,
    newTimezone: 'Asia/Kamchatka',
}

function seat(
    move: MyRegistrationReschedule | null = firstMove,
    overrides: Partial<MyRegistrationItem> = {},
): MyRegistrationItem {
    return zMyRegistrationResponse.parse({
        registration: {
            registrationId,
            groupId,
            eventId: 'moved-event',
            isGroupAuthor: true,
            participant: { name: 'Участник переноса', email: 'reschedule@example.test' },
            event: {
                title: 'Перенесённое событие',
                url: '/api/v1/ru/events/moved-event',
                startsAt: move?.newStartsAt ?? firstMove.oldStartsAt,
                endsAt: null,
                timezone: move?.newTimezone ?? firstMove.oldTimezone,
                published: true,
                lastReschedule: move,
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
                    cutoffAt: '2027-03-14T09:15:00Z',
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

function list(items: MyRegistrationItem[], locale: Locale, period: 'current' | 'past') {
    const data = zCabinetEventsResponse.parse({
        items,
        groups: {},
        counts: {
            current: period === 'current' ? items.length : 0,
            past: period === 'past' ? items.length : 0,
            cancelled: 0,
        },
        profile: { email: 'reschedule@example.test', name: null },
        pagination: { page: 1, pageSize: 20, totalItems: items.length },
    })

    return <CabinetList data={data} locale={locale} period={period} />
}

function interactivePlace(item: MyRegistrationItem, locale: Locale) {
    return (
        <ParticipantSessionContext value={testSession(ownerUserId)}>
            <TestQuerySnapshot
                queryKey={participantKeys.detail(ownerUserId, 'place', locale, registrationId)}
                data={{ registration: item }}
            >
                <CabinetDetailReader
                    kind="place"

                    locale={locale}
                    resourceId={registrationId}
                />
            </TestQuerySnapshot>
        </ParticipantSessionContext>
    )
}

beforeEach(() => {
    sessionStorage.clear()
    localStorage.clear()
})

describe.each(['ru', 'en'] as const)('Принятый перенос: %s', (locale) => {
    const labels = getMessages(locale)
    const text = labels.cabinet.reschedule

    it('показывает краткий Notice списка с актуальным началом и поясом', async () => {
        const screen = await render(list([seat()], locale, 'current'))
        const notice = screen.getByRole('region', { name: text.title, exact: true })
        await expect.element(notice.getByText(labels.cabinet.list.rescheduledTitle)).toBeVisible()
        await expect.element(notice).toMatchTextContent('12:30')
        await expect.element(notice).toMatchTextContent('UTC+3')
        const times = screen.container
            .querySelector(`section[aria-label="${text.title}"]`)
            ?.querySelectorAll('time')
        expect(Array.from(times ?? [], (time) => time.getAttribute('datetime'))).toStrictEqual([
            firstMove.newStartsAt,
        ])
    })

    it.each(['place', 'group'] as const)(
        'показывает перенос при первом визите в %s без прежних данных браузера',
        async (view) => {
            const item = seat()
            const group = {
                groupId,
                eventId: item.eventId,
                isGroupAuthor: true,
                registrationMode: 'group' as const,
                event: item.event,
                seats: [item],
                amountMinor: 0,
                currency: null,
                holdExpiresAt: null,
            }
            const views = {
                place: <CabinetPlace item={item} locale={locale} />,
                group: <CabinetGroup group={group} locale={locale} />,
            }
            const screen = await render(views[view])
            const notice = screen.getByRole('region', { name: text.title, exact: true })
            await expect.element(notice).toBeVisible()
            await expect.element(notice.getByText(text.previous, { exact: true })).toBeVisible()
            await expect.element(notice.getByText(text.next, { exact: true })).toBeVisible()
            await expect.element(notice).toMatchTextContent('America/New_York · UTC-5')
            await expect.element(notice).toMatchTextContent('Europe/Moscow')
            await expect.element(notice).toMatchTextContent('UTC+3')
            await expect.element(notice).toMatchTextContent(locale === 'ru' ? '01:30' : '1:30')
            await expect.element(notice).toMatchTextContent('12:30')
            await expect.element(notice.getByText(text.conditions, { exact: true })).toBeVisible()
            const times = screen.container
                .querySelector(`section[aria-label="${text.title}"]`)
                ?.querySelectorAll('time')
            expect(Array.from(times ?? [], (time) => time.getAttribute('datetime'))).toStrictEqual([
                firstMove.oldStartsAt,
                firstMove.newStartsAt,
            ])
            expect(sessionStorage).toHaveLength(0)
            expect(localStorage).toHaveLength(0)
        },
    )

    it('заменяет последний перенос свежим GET, сохраняя актуальное начало и прямую ссылку', async () => {
        const fresh = seat(nextMove)
        const fetchMock = vi.fn().mockResolvedValue(Response.json({ registration: fresh }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(interactivePlace(seat(), locale))
        globalThis.dispatchEvent(new Event('focus'))
        const notice = screen.getByRole('region', { name: text.title, exact: true })
        await expect.element(notice).toMatchTextContent('Asia/Kamchatka')
        await expect.element(notice).toMatchTextContent('UTC+12')
        await expect.element(notice).not.toMatchTextContent('America/New_York')
        const times = screen
            .getByRole('region', { name: labels.cabinet.placeRecord.details, exact: true })
            .element()
            .querySelectorAll('time')
        expect(Array.from(times, (time) => time.getAttribute('datetime'))).toStrictEqual([
            nextMove.oldStartsAt,
            nextMove.newStartsAt,
        ])
        const fields = [...screen.container.querySelectorAll('dl > div')]
        const start = fields
            .find(
                (field) =>
                    field.querySelector('dt')?.textContent === labels.cabinet.eventDetails.startsAt,
            )
            ?.querySelector('dd')
        expect(start?.textContent).toContain(locale === 'ru' ? '00:30' : '12:30 AM')
        expect(start?.textContent).toContain('UTC+12')
        await expect
            .element(screen.getByRole('link', { name: labels.cabinet.openEvent }))
            .toHaveAttribute('href', `/${locale}/events/moved-event`)
        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(fetchMock).toHaveBeenCalledWith(
            `/api/participant/registrations/${registrationId}?locale=${locale}`,
            expect.objectContaining({ method: 'GET', cache: 'no-store' }),
        )
    })

    it('сохраняет принятый факт A → B → A и пояса снимков после правки текущего пояса', async () => {
        const back = {
            ...nextMove,
            newStartsAt: firstMove.oldStartsAt,
            newTimezone: firstMove.oldTimezone,
        }
        const item = seat(back)
        item.event.timezone = 'Asia/Tokyo'
        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        const notice = screen.getByRole('region', { name: text.title, exact: true })
        await expect.element(notice).toMatchTextContent('Europe/Moscow')
        await expect.element(notice).toMatchTextContent('America/New_York')
        await expect.element(notice).not.toMatchTextContent('Asia/Tokyo')
        await expect.element(screen.getByText('Asia/Tokyo', { exact: true })).toBeVisible()
    })

    it('обновляет current/past только по ответам API и сохраняет ссылки события и заявки', async () => {
        const item = seat()
        const links = [
            {
                href: `/${locale}/events/${item.eventId}`,
                name: `${labels.cabinet.openEvent}: ${item.event.title}, ${item.participant.name}`,
            },
            {
                href: `/${locale}/cabinet/event-registrations/${item.groupId}`,
                name: labels.cabinet.paymentsAndRefunds,
            },
        ]
        const screen = await render(list([item], locale, 'current'))

        const expectLinks = async () => {
            for (const { href, name } of links) {
                await expect
                    .element(screen.getByRole('link', { name, exact: true }))
                    .toHaveAttribute('href', href)
            }
        }

        await expectLinks()
        await screen.rerender(list([], locale, 'current'))
        await expect
            .element(screen.getByText(labels.cabinet.emptyCurrentTitle, { exact: true }))
            .toBeVisible()
        await expect
            .element(screen.getByRole('region', { name: text.title, exact: true }))
            .not.toBeInTheDocument()
        await screen.rerender(list([seat(nextMove)], locale, 'past'))
        await expectLinks()
        await expect
            .element(screen.getByRole('region', { name: text.title, exact: true }))
            .toMatchTextContent('UTC+12')
        expect(
            screen.container
                .querySelector(`section[aria-label="${text.title}"] time`)
                ?.getAttribute('datetime'),
        ).toBe(nextMove.newStartsAt)
        await screen.rerender(list([], locale, 'past'))
        await expect
            .element(screen.getByText(labels.cabinet.emptyPastTitle, { exact: true }))
            .toBeVisible()
        await screen.rerender(list([item], locale, 'current'))
        await expectLinks()
        await screen.rerender(<CabinetPlace item={item} locale={locale} />)
        await expect
            .element(screen.getByText(item.participant.email, { exact: true }))
            .toBeVisible()
    })

    it('не выводит перенос из новой даты без серверного факта', async () => {
        const item = seat(null)
        const screen = await render(<CabinetPlace item={item} locale={locale} />)
        item.event.startsAt = nextMove.newStartsAt
        await screen.rerender(<CabinetPlace item={item} locale={locale} />)
        await expect
            .element(screen.getByRole('region', { name: text.title, exact: true }))
            .not.toBeInTheDocument()
    })

    it('сохраняет основание прежней отмены и её денежный результат после переноса', async () => {
        const item = seat(null, {
            status: 'cancelled',
            amountMinor: 12_500,
            currency: 'RUB',
            cancellation: {
                cancellationId: '019b1000-0000-7000-8000-000000000005',
                registrationId,
                groupId,
                status: 'cancelled',
                cancelledAt: '2027-03-13T23:30:00Z',
                actorId: ownerUserId,
                startsAtAtCancellation: firstMove.oldStartsAt,
                refundWindow: 'less_than_24h',
            },
            financial: {
                status: 'no_refund',
                reason: 'less_than_24_hours',
                payments: [],
                refunds: [],
            },
        })
        const moved = { ...item, event: seat(nextMove).event }
        const fetchMock = vi.fn().mockResolvedValue(Response.json({ registration: moved }))
        vi.stubGlobal('fetch', fetchMock)
        const screen = await render(interactivePlace(item, locale))
        const snapshotName = labels.cabinet.cancellationSnapshot.title
        const snapshot = screen.getByRole('region', { name: snapshotName, exact: true })
        const before = screen.container.querySelector(
            `section[aria-label="${snapshotName}"]`,
        )?.textContent
        globalThis.dispatchEvent(new Event('focus'))
        await expect
            .element(screen.getByRole('region', { name: text.title, exact: true }))
            .toBeVisible()
        await expect.element(snapshot).toHaveTextContent(before ?? '')
        await expect
            .element(snapshot)
            .toMatchTextContent(labels.cabinet.cancellationSnapshot.windows.less_than_24h)
        await expect
            .element(screen.getByRole('region', { name: labels.cabinet.place.refund, exact: true }))
            .toMatchTextContent(labels.status.states.paymentNoRefund)
        await expect
            .element(screen.getByRole('region', { name: labels.status.place, exact: true }))
            .toMatchTextContent(labels.status.states.bookingCancelled)
        expect(fetchMock).toHaveBeenCalledTimes(1)
        expect(fetchMock).toHaveBeenCalledWith(
            expect.any(String),
            expect.objectContaining({ method: 'GET' }),
        )
    })
})

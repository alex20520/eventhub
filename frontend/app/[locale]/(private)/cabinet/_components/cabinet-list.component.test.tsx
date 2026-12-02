import type { MyRegistrationItem, MyRegistrationsResponse } from '@repo/api'

import { zMyRegistrationsResponse } from '@repo/api/schemas'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'

import { getMessages } from '#/i18n/messages'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'
import { CabinetSessionBoundary } from '@/[locale]/(private)/cabinet/_components/cabinet-session-boundary'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const groupId = '019b1000-0000-7000-8000-000000000004'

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
    pagination?: MyRegistrationsResponse['pagination'],
): MyRegistrationsResponse {
    return zMyRegistrationsResponse.parse({
        items,
        pagination: pagination ?? { page: 1, pageSize: 20, totalItems: items.length },
    })
}

function verifiedList(data: MyRegistrationsResponse) {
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

afterEach(() => {
    sessionStorage.clear()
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
            await expect
                .element(screen.getByRole('link', { name: labels.viewCurrent }))
                .toHaveAttribute('href', `/${locale}/cabinet?period=current`)
            await expect
                .element(screen.getByRole('link', { name: labels.viewPast }))
                .toHaveAttribute('aria-current', 'page')
            await expect
                .element(
                    screen.getByText(
                        labels.pagePosition.replace('{page}', '2').replace('{pages}', '3'),
                    ),
                )
                .toBeVisible()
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
        await expect.element(screen.getByText(own.participant.email)).not.toBeInTheDocument()

        confirmSession(Response.json({ user: { id: ownerUserId } }))
        await expect.element(screen.getByText(own.participant.name)).toBeVisible()
        await expect.element(screen.getByText(own.participant.email)).toBeVisible()
        await expect
            .element(screen.getByRole('link', { name: own.event.title }))
            .toHaveAttribute('href', `/ru/cabinet/registrations/${own.registrationId}`)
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
        await expect.element(screen.getByText(first.participant.email)).toBeVisible()
        await expect.element(screen.getByText(second.participant.email)).toBeVisible()
        expect(
            screen
                .getByRole('list')
                .getByRole('link')
                .elements()
                .map((link) => link.getAttribute('href')),
        ).toStrictEqual(
            [first, second].map((item) => `/ru/cabinet/registrations/${item.registrationId}`),
        )
        expect(fetch).not.toHaveBeenCalled()
    })

    it('показывает собственное место автора один раз по ID, сохраняя порядок и другие места того же события', async () => {
        const own = seat(5, { isGroupAuthor: true })
        const colleague = seat(3, { isGroupAuthor: true })
        const data = response([own, colleague, { ...own }])
        const screen = await render(<CabinetList data={data} locale="ru" period="current" />)

        expect(screen.getByRole('listitem').elements()).toHaveLength(2)
        expect(screen.getByText(own.participant.email).elements()).toHaveLength(1)
        expect(
            screen
                .getByRole('list')
                .getByRole('link')
                .elements()
                .map((link) => link.getAttribute('href')),
        ).toStrictEqual(
            [own, colleague].map((item) => `/ru/cabinet/registrations/${item.registrationId}`),
        )
        expect(data.items).toHaveLength(3)
    })

    it.each(['ROLE_ADMIN', 'ROLE_ORGANIZER'])(
        'показывает при %s только личную серверную выдачу без запроса общего реестра',
        async (role) => {
            vi.mocked(fetch).mockResolvedValueOnce(
                Response.json({
                    user: { id: ownerUserId, roles: ['ROLE_PARTICIPANT', role] },
                }),
            )
            const own = seat(3)
            const managed = seat(5, { isGroupAuthor: true })
            const screen = await render(verifiedList(response([own, managed])))

            await expect.element(screen.getByText(own.participant.email)).toBeVisible()
            await expect.element(screen.getByText(managed.participant.email)).toBeVisible()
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
                    .getByRole('link')
                    .elements()
                    .map((link) => link.getAttribute('href')),
            ).toStrictEqual(items.map((item) => `/ru/cabinet/registrations/${item.registrationId}`))
            expect(fetch).not.toHaveBeenCalled()
        },
    )
})

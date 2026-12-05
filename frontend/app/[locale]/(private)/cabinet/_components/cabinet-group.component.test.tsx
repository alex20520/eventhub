import type { MyRegistrationGroup, MyRegistrationGroupSeat, MyRegistrationItem } from '@repo/api'

import { zMyRegistrationGroupResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page as browserPage } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { CabinetListCard } from '@/[locale]/(private)/cabinet/_components/cabinet-list-card'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'

const groupId = '019b1000-0000-7000-8000-000000000004'

afterEach(() => {
    document.documentElement.removeAttribute('data-theme')
})
const event = {
    title: 'Групповая заявка на событие',
    url: '/api/v1/ru/events/cabinet-event',
    startsAt: '2099-12-10T12:00:00Z',
    endsAt: null,
    timezone: 'Europe/Moscow',
    published: true,
    lastReschedule: null,
}

function seat(
    index: number,
    overrides: Partial<MyRegistrationGroupSeat> = {},
): MyRegistrationGroupSeat {
    return {
        registrationId: `019b1000-0000-7000-8000-${String(index).padStart(12, '0')}`,
        participant: { name: `Коллега ${index}`, email: `colleague-${index}@example.test` },
        status: 'confirmed',
        amountMinor: 0,
        currency: null,
        holdExpiresAt: null,
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            cancel: {
                allowed: false,
                reason: 'cancellation_closed',
                cutoffAt: '2099-12-10T11:45:00Z',
                financialConsequence: null,
            },
            pay: null,
        },
        ...overrides,
    }
}

function group(
    seats = [seat(3), seat(5)],
    overrides: Partial<MyRegistrationGroup> = {},
): MyRegistrationGroup {
    return zMyRegistrationGroupResponse.parse({
        group: {
            registrationMode: 'group',
            groupId,
            eventId: 'cabinet-event',
            isGroupAuthor: true,
            event,
            amountMinor: 0,
            currency: null,
            holdExpiresAt: null,
            seats,
            ...overrides,
        },
    }).group
}

function item(overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return zMyRegistrationResponse.parse({
        registration: {
            ...seat(3),
            groupId,
            eventId: 'cabinet-event',
            event,
            createdAt: '2099-12-01T10:00:00Z',
            isGroupAuthor: true,
            ...overrides,
        },
    }).registration
}

describe.each(['ru', 'en'] as const)('Групповая заявка: %s', (locale) => {
    const labels = getMessages(locale)

    it.each(['light', 'dark'])('переносит длинные данные без потери ссылок: %s', async (theme) => {
        document.documentElement.dataset.theme = theme
        const title = 'ДлинноеНазваниеМероприятия'.repeat(8)
        const name = 'ОченьДлинноеИмяУчастника'.repeat(6)
        const data = group(
            [
                seat(3, {
                    participant: { name, email: `${'participant'.repeat(15)}@example.test` },
                }),
            ],
            { event: { ...event, title } },
        )
        const screen = await render(
            <main className="eventhub-container">
                <CabinetGroup group={data} locale={locale} />
            </main>,
        )

        try {
            for (const width of [320, 390, 768, 1440, 1920]) {
                await browserPage.viewport(width, 900)
                await expect.element(screen.getByRole('heading', { name: title })).toBeVisible()
                await expect.element(screen.getByText(name, { exact: true })).toBeVisible()
                expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(
                    globalThis.innerWidth,
                )

                const headingStyle = getComputedStyle(
                    screen.getByRole('heading', { name: title }).element(),
                )
                expect(headingStyle.fontFamily).toContain('Prata')
                expect(headingStyle.fontSize).toBe(`${Math.min(52, Math.max(32, width * 0.04))}px`)
                const sectionStyle = getComputedStyle(
                    screen
                        .getByRole('heading', { name: labels.cabinet.placeRecord.details })
                        .element(),
                )
                expect(sectionStyle.fontSize).toBe(width < 768 ? '20px' : '22px')

                for (const value of screen.container.querySelectorAll(
                    'td, dd, [data-slot="badge"]',
                )) {
                    const style = getComputedStyle(value)
                    expect(style.fontSize).toBe('14px')
                    expect(style.lineHeight).toBe('20px')
                }

                const technical = screen.container.querySelector(
                    '[data-typography-preset="technical-value"]',
                )!
                expect(getComputedStyle(technical).fontSize).toBe('14px')
                expect(getComputedStyle(technical).lineHeight).toBe('20px')

                for (const link of screen.getByRole('link').elements()) {
                    expect(link.getBoundingClientRect().height).toBeGreaterThanOrEqual(44)
                    link.focus()
                    await expect.element(link).toHaveFocus()
                }
            }
        } finally {
            await browserPage.viewport(1280, 720)
        }
    })

    it('показывает весь серверный состав автору в таблице', async () => {
        const fetchMock = vi.fn()
        vi.stubGlobal('fetch', fetchMock)
        const data = group([
            seat(3),
            seat(5, { status: 'pending_payment', holdExpiresAt: '2099-12-01T10:15:00Z' }),
            seat(6, { status: 'expired' }),
            seat(7, { status: 'cancelled' }),
        ])
        const screen = await render(<CabinetGroup group={data} locale={locale} />)
        const statuses = [
            labels.status.states.placeConfirmed,
            labels.status.states.bookingPending,
            labels.status.states.bookingExpired,
            labels.status.states.bookingCancelled,
        ]
        expect(screen.container.querySelectorAll('tbody')).toHaveLength(4)

        for (const [index, place] of data.seats.entries()) {
            const article = screen.getByRole('rowgroup', {
                name: place.participant.name,
                exact: true,
            })
            await expect.element(article).toMatchTextContent(place.participant.email)
            await expect.element(article).toMatchTextContent(statuses[index]!)
            expect(article.getByRole('link').elements()).toHaveLength(0)
        }

        expect(fetchMock).not.toHaveBeenCalled()
        expect(screen.container.textContent).not.toContain('author@example.test')
        expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
    })

    it('суммирует доли одного платежа и сохраняет частичный возврат отдельно от стоимости оставшихся мест', async () => {
        const paid = {
            paymentId: '019b1000-0000-7000-8000-000000000010',
            status: 'succeeded',
            amountMinor: 12_500,
            currency: 'RUB',
            capturedAt: '2099-12-01T10:00:00Z',
            accountedAt: '2099-12-01T10:00:00Z',
            signedSuccessReceivedAt: '2099-12-01T10:00:00Z',
            reviewStatus: 'not_required',
        } as const
        const first = seat(3, { amountMinor: 12_500, currency: 'RUB', payment: [paid] })
        const second = seat(5, {
            status: 'cancelled',
            amountMinor: 12_500,
            currency: 'RUB',
            payment: [paid],
            refund: [
                {
                    refundId: '019b1000-0000-7000-8000-000000000011',
                    paymentId: paid.paymentId,
                    status: 'failed',
                    reason: 'cancelled_share',
                    amountMinor: 12_500,
                    currency: 'RUB',
                },
            ],
        })
        const data = group([first, second], { amountMinor: 12_500, currency: 'RUB' })
        const screen = await render(<CabinetGroup group={data} locale={locale} />)
        expect(
            [...screen.container.querySelectorAll('[data-slot="badge"]')].map(
                (badge) => badge.textContent,
            ),
        ).toContain(labels.status.states.paymentPaid)
        const firstArticle = screen.getByRole('rowgroup', { name: first.participant.name })
        const secondArticle = screen.getByRole('rowgroup', { name: second.participant.name })
        await expect.element(firstArticle).toMatchTextContent(labels.status.states.placeConfirmed)
        await expect
            .element(secondArticle)
            .toMatchTextContent(labels.status.states.bookingCancelled)
        const details = screen.getByRole('region', { name: labels.cabinet.placeRecord.details })
        const total = details.element().querySelector('dl > div:last-child dd')
        expect(total?.textContent).toBe(eventPrice(data, locale))
        const finances = screen.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
        const fields = [...finances.element().querySelectorAll('dl > div')]
        expect(
            fields.map((field) => [
                field.querySelector('dt')?.textContent,
                field.querySelector('dd')?.textContent,
            ]),
        ).toStrictEqual([
            [
                labels.status.states.paymentPaid,
                eventPrice({ amountMinor: 25_000, currency: 'RUB' }, locale),
            ],
            [labels.cabinet.place.refundFailed, eventPrice(second.refund![0]!, locale)],
        ])
        expect(
            finances.getByText(labels.status.states.paymentPaid, { exact: true }).elements(),
        ).toHaveLength(1)
    })

    it('суммирует доли одного платежа выше MAX_SAFE_INTEGER без округления и повторных строк', async () => {
        const amountMinor = '9007199254740993'
        const payment = {
            paymentId: '019b1000-0000-7000-8000-000000000010',
            status: 'succeeded',
            amountMinor,
            currency: 'RUB',
            capturedAt: '2099-12-01T10:00:00Z',
            accountedAt: '2099-12-01T10:00:00Z',
            signedSuccessReceivedAt: '2099-12-01T10:00:00Z',
            reviewStatus: 'not_required',
        } as const
        const first = seat(3, { amountMinor, currency: 'RUB', payment: [payment] })
        const second = seat(5, { amountMinor, currency: 'RUB', payment: [payment] })
        const screen = await render(
            <CabinetGroup
                group={group([first, second], {
                    amountMinor: '18014398509481986',
                    currency: 'RUB',
                })}
                locale={locale}
            />,
        )
        const finances = screen.getByRole('region', { name: labels.cabinet.paymentsAndRefunds })
        const fields = finances.element().querySelectorAll('dl > div')
        expect(fields).toHaveLength(1)
        expect(fields[0]?.querySelector('dt')?.textContent).toBe(labels.status.states.paymentPaid)
        expect(fields[0]?.querySelector('dd')?.textContent).toBe(
            locale === 'ru'
                ? '180\u00A0143\u00A0985\u00A0094\u00A0819,86\u00A0₽'
                : 'RUB\u00A0180,143,985,094,819.86',
        )
    })

    describe.each(['список', 'детали'] as const)('Ссылка «Вся заявка»: %s', (view) => {
        it.each([0, 12_500])(
            'ссылка автора в списке ведёт на экран, детали не ссылаются на себя, стоимость %i',
            async (amountMinor) => {
                const fetchMock = vi.fn()
                vi.stubGlobal('fetch', fetchMock)
                const place = item({ amountMinor, currency: amountMinor === 0 ? null : 'RUB' })
                const screen = await render(
                    view === 'список' ? (
                        <CabinetListCard item={place} locale={locale} />
                    ) : (
                        <CabinetPlace item={place} locale={locale} />
                    ),
                )
                const link = screen.getByRole('link', {
                    name: labels.cabinet.paymentsAndRefunds,
                    exact: true,
                })

                expect(
                    link.elements().map((element) => element.getAttribute('href')),
                ).toStrictEqual(
                    view === 'список' ? [`/${locale}/cabinet/event-registrations/${groupId}`] : [],
                )

                expect(fetchMock).not.toHaveBeenCalled()
            },
        )

        it('ссылка коллеги ведёт на его проекцию, авторская оплата скрыта даже при pay.allowed', async () => {
            const place = item({
                isGroupAuthor: false,
                actions: {
                    ...seat(3).actions,
                    pay: {
                        allowed: true,
                        reason: null,
                        groupId,
                        paymentVersion: 1,
                        amountMinor: 12_500,
                        currency: 'RUB',
                        holdExpiresAt: '2099-12-01T10:15:00Z',
                        paymentStatusUrl: `/api/v1/registration-groups/${groupId}/payment-status`,
                    },
                },
            })
            const screen = await render(
                view === 'список' ? (
                    <CabinetListCard item={place} locale={locale} />
                ) : (
                    <CabinetPlace item={place} locale={locale} />
                ),
            )
            expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
            const link = screen.getByRole('link', {
                name: labels.cabinet.registration,
                exact: true,
            })

            expect(link.elements().map((element) => element.getAttribute('href'))).toStrictEqual(
                view === 'список' ? [`/${locale}/cabinet/event-registrations/${groupId}`] : [],
            )
        })
    })
})

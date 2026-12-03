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

    it('показывает весь серверный состав автору без собственного места и отдельные ссылки', async () => {
        const fetchMock = vi.fn()
        vi.stubGlobal('fetch', fetchMock)
        const data = group([
            seat(3),
            seat(5, { status: 'pending_payment', holdExpiresAt: '2099-12-01T10:15:00Z' }),
            seat(6, { status: 'expired' }),
            seat(7, { status: 'cancelled' }),
        ])
        const screen = await render(<CabinetGroup group={data} locale={locale} />)
        await expect
            .element(screen.getByRole('link', { name: labels.paymentResult.open }))
            .toHaveAttribute('href', `/${locale}/registration-groups/${data.groupId}/result`)
        const statuses = [
            labels.status.states.placeConfirmed,
            labels.status.states.bookingPending,
            labels.status.states.bookingExpired,
            labels.status.states.bookingCancelled,
        ]
        expect(screen.getByRole('listitem').elements()).toHaveLength(4)

        for (const [index, place] of data.seats.entries()) {
            const article = screen.getByRole('article', {
                name: place.participant.name,
                exact: true,
            })
            await expect.element(article).toMatchTextContent(place.participant.email)
            await expect
                .element(article.getByRole('region', { name: labels.status.place, exact: true }))
                .toMatchTextContent(statuses[index]!)
            await expect
                .element(article.getByRole('link'))
                .toHaveAttribute('href', `/${locale}/cabinet/registrations/${place.registrationId}`)
        }

        expect(fetchMock).not.toHaveBeenCalled()
        expect(screen.container.textContent).not.toContain('author@example.test')
        expect(screen.container.querySelector('a[href*="checkout"]')).toBeNull()
    })

    it('сохраняет отдельные денежные результаты и серверную сумму при частичной отмене', async () => {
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
        const firstArticle = screen.getByRole('article', { name: first.participant.name })
        const secondArticle = screen.getByRole('article', { name: second.participant.name })
        await expect
            .element(firstArticle.getByRole('region', { name: labels.status.payment }))
            .toMatchTextContent(labels.status.states.paymentPaid)
        await expect
            .element(firstArticle.getByRole('region', { name: labels.cabinet.place.refund }))
            .toMatchTextContent(labels.cabinet.place.refundUnknown)
        await expect
            .element(secondArticle.getByRole('region', { name: labels.status.place }))
            .toMatchTextContent(labels.status.states.bookingCancelled)
        await expect
            .element(secondArticle.getByRole('region', { name: labels.cabinet.place.refund }))
            .toMatchTextContent(labels.cabinet.place.refundFailed)
        const total = screen.container.querySelector('dl dd')
        expect(total?.textContent).toBe(eventPrice(data, locale))
    })

    describe.each(['список', 'детали'] as const)('Ссылка «Вся заявка»: %s', (view) => {
        it.each([0, 12_500])(
            'остаётся у автора без pay.allowed, стоимость %i',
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
                await expect
                    .element(
                        screen.getByRole('link', { name: labels.cabinet.wholeGroup, exact: true }),
                    )
                    .toHaveAttribute('href', `/${locale}/cabinet/registration-groups/${groupId}`)
                expect(fetchMock).not.toHaveBeenCalled()
            },
        )

        it('скрыта у коллеги даже при наличии groupId и pay.allowed', async () => {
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
            expect(screen.container.querySelector('a[href*="registration-groups"]')).toBeNull()
        })
    })
})

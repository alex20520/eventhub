import type { CancellationPayment, MyRegistrationGroup, MyRegistrationItem } from '@repo/api'

import { zMyRegistrationGroupResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { createElement } from 'react'
import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it } from 'vitest'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { eventFixture } from '#/tests/fixtures/catalog/event'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'
import { EventCard } from '@/[locale]/(public)/(home)/_components/event-card'

const groupId = '019b1000-0000-7000-8000-000000000004'

function place(overrides: Partial<MyRegistrationItem> = {}): MyRegistrationItem {
    return zMyRegistrationResponse.parse({
        registration: {
            registrationId: '019b1000-0000-7000-8000-000000000003',
            groupId,
            eventId: 'money-event',
            isGroupAuthor: false,
            participant: { name: 'Коллега', email: 'colleague@example.test' },
            event: {
                title: 'Событие с новой ценой',
                url: '/api/v1/ru/events/money-event',
                startsAt: '2099-12-10T12:00:00Z',
                endsAt: null,
                timezone: 'Europe/Moscow',
                published: true,
                lastReschedule: null,
            },
            status: 'confirmed',
            createdAt: '2099-12-01T10:00:00Z',
            holdExpiresAt: null,
            amountMinor: 12_345,
            currency: 'USD',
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
        },
    }).registration
}

function group(seats: MyRegistrationItem[], amountMinor: number | string): MyRegistrationGroup {
    return zMyRegistrationGroupResponse.parse({
        group: {
            groupId,
            eventId: 'money-event',
            isGroupAuthor: true,
            event: seats[0]!.event,
            seats,
            amountMinor,
            currency: seats[0]!.currency,
            holdExpiresAt: null,
        },
    }).group
}

describe.each(['ru', 'en'] as const)('Денежные снимки кабинета: %s', (locale) => {
    const labels = getMessages(locale)

    it.each([12_345, '12345'])('сохраняет число/decimal string %s из DTO', (amountMinor) => {
        const item = place({ amountMinor })
        expect(item.amountMinor).toBe(amountMinor)
        expect(eventPrice(item, locale)).toBe(locale === 'ru' ? '123,45\u00A0$' : '$123.45')
        const html = renderToStaticMarkup(createElement(CabinetPlace, { item, locale }))
        expect(html).toContain(`<dd>${eventPrice(item, locale)}</dd>`)
    })

    it.each([
        {
            amountMinor: Number.MAX_SAFE_INTEGER,
            en: '$90,071,992,547,409.91',
            ru: '90\u00A0071\u00A0992\u00A0547\u00A0409,91\u00A0$',
        },
        {
            amountMinor: '9007199254740993',
            en: '$90,071,992,547,409.93',
            ru: '90\u00A0071\u00A0992\u00A0547\u00A0409,93\u00A0$',
        },
        {
            amountMinor: '9223372036854775807',
            en: '$92,233,720,368,547,758.07',
            ru: '92\u00A0233\u00A0720\u00A0368\u00A0547\u00A0758,07\u00A0$',
        },
    ])('показывает точную цену и серверный итог $amountMinor', ({ amountMinor, en, ru }) => {
        const item = place({ amountMinor })
        const expected = locale === 'ru' ? ru : en
        expect(eventPrice(item, locale)).toBe(expected)
        const html = renderToStaticMarkup(
            createElement(CabinetGroup, {
                group: group([item], amountMinor),
                locale,
            }),
        )
        expect(html.split(`<dd>${expected}</dd>`)).toHaveLength(3)
    })

    it.each([0, '0'])('показывает бесплатное место %s без валюты', (amountMinor) => {
        const item = place({ amountMinor, currency: null })
        expect(eventPrice(item, locale)).toBe(locale === 'ru' ? 'Бесплатно' : 'Free')
        const html = renderToStaticMarkup(createElement(CabinetPlace, { item, locale }))
        expect(html).toContain(`<dd>${labels.booking.free}</dd>`)
        expect(html).toContain(labels.cabinet.place.paymentNotRequired)
        expect(html).not.toContain('USD')
        expect(html).not.toContain('$')
        const groupHtml = renderToStaticMarkup(
            createElement(CabinetGroup, { group: group([item], amountMinor), locale }),
        )
        expect(groupHtml.split(`<dd>${labels.booking.free}</dd>`)).toHaveLength(3)
    })

    it('отклоняет небезопасное числовое значение в DTO до форматирования', () => {
        const amountMinor = Number.MAX_SAFE_INTEGER + 1
        expect(
            zMyRegistrationResponse.safeParse({ registration: { ...place(), amountMinor } })
                .success,
        ).toBe(false)
        expect(
            zMyRegistrationGroupResponse.safeParse({
                group: { ...group([place()], 12_345), amountMinor },
            }).success,
        ).toBe(false)
    })

    it('отделяет новую цену каталога, снимок места и сумму оставшихся мест', () => {
        const item = place()
        const catalogue = eventFixture({
            sourceId: item.eventId,
            title: item.event.title,
            amountMinor: 99_999,
            currency: 'USD',
        })
        const catalogueHtml = renderToStaticMarkup(
            createElement(EventCard, { event: catalogue, locale }),
        )
        const placeHtml = renderToStaticMarkup(createElement(CabinetPlace, { item, locale }))
        const cancelled = place({
            registrationId: '019b1000-0000-7000-8000-000000000005',
            status: 'cancelled',
            amountMinor: 54_321,
        })
        const data = group([item, cancelled], 12_345)
        const groupHtml = renderToStaticMarkup(createElement(CabinetGroup, { group: data, locale }))

        expect(catalogueHtml).toContain(eventPrice(catalogue, locale))
        expect(placeHtml).toContain(`<dd>${eventPrice(item, locale)}</dd>`)
        expect(groupHtml).toContain(`<dd>${eventPrice(data, locale)}</dd></dl>`)
        expect(groupHtml).toContain(`<dd>${eventPrice(cancelled, locale)}</dd>`)
        expect(placeHtml).not.toContain(eventPrice(catalogue, locale))
        expect(groupHtml).not.toContain(eventPrice(catalogue, locale))
        expect(groupHtml).not.toContain(
            eventPrice({ amountMinor: 66_666, currency: 'USD' }, locale),
        )
    })

    it('показывает точные доли оплаты и возврата коллеги и получателя-плательщика', () => {
        const paid: CancellationPayment = {
            paymentId: '019b1000-0000-7000-8000-000000000010',
            status: 'succeeded',
            amountMinor: '9007199254740993',
            currency: 'USD',
            capturedAt: '2099-12-01T10:00:00Z',
            accountedAt: '2099-12-01T10:00:00Z',
            signedSuccessReceivedAt: '2099-12-01T10:00:00Z',
            reviewStatus: 'refund_pending',
        }
        const returned = {
            refundId: '019b1000-0000-7000-8000-000000000011',
            paymentId: paid.paymentId,
            status: 'reserved',
            reason: 'cancelled_share',
            amountMinor: '9007199254740991',
            currency: 'USD',
        } as const
        const item = place({
            status: 'cancelled',
            amountMinor: '9223372036854775807',
            payment: [paid],
            refund: [returned],
        })
        const html = renderToStaticMarkup(createElement(CabinetPlace, { item, locale }))
        const paymentHtml = html.slice(html.indexOf(`aria-label="${labels.status.payment}"`))
        const refundHtml = html.slice(html.indexOf(`aria-label="${labels.cabinet.place.refund}"`))
        const expectedPayment =
            locale === 'ru'
                ? '90\u00A0071\u00A0992\u00A0547\u00A0409,93\u00A0$'
                : '$90,071,992,547,409.93'
        const expectedRefund =
            locale === 'ru'
                ? '90\u00A0071\u00A0992\u00A0547\u00A0409,91\u00A0$'
                : '$90,071,992,547,409.91'

        expect(paymentHtml).toContain(expectedPayment)
        expect(paymentHtml).toContain(labels.cabinet.place.paymentShare)
        expect(refundHtml).toContain(expectedRefund)
        expect(refundHtml).toContain(labels.cabinet.place.refundPayer)
        expect(refundHtml).not.toContain(expectedPayment)
        expect(paymentHtml).not.toContain(eventPrice(item, locale))
        expect(html).not.toContain('checkout')
        expect(html).not.toContain('registration-groups')
    })
})

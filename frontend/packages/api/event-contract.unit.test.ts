import { en, Faker } from '@faker-js/faker'
import { getEvent, listEvents } from '@repo/api'
import { createClient } from '@repo/api/client'
import {
    zEventCatalogItem as eventCatalogItemSchema,
    zEventCatalogPagination as eventCatalogPaginationSchema,
    zEventCatalogResponse as eventCatalogResponseSchema,
    zEventView as eventViewSchema,
} from '@repo/api/schemas'
import { describe, expect, it } from 'vitest'

import { fakeEventView } from '~/packages/api/codegen/faker/createEventView'

import { getMockResponse } from './mock-client'

const event = {
    sourceId: 'event-contract',
    title: 'Event',
    description: '',
    startsAt: '2030-01-01T12:00:00+03:00',
    timezone: 'Europe/Moscow',
    capacity: 10,
    programmeItems: null,
    body: '',
    endsAt: null,
    city: null,
    topic: null,
    speakers: [],
    venue: null,
    amountMinor: 0,
    currency: null,
    registrationOpensAt: null,
    availability: {
        availableSeats: 10,
        canRegister: true,
        reason: null,
        calculatedAt: '2026-11-26T12:00:00+03:00',
    },
}

describe('контракт цены события', () => {
    const schemas = [
        { name: 'каталог', schema: eventCatalogItemSchema },
        { name: 'детали', schema: eventViewSchema },
    ]

    describe.each(schemas)('$name', ({ schema }) => {
        it.each([
            0,
            Number.MAX_SAFE_INTEGER,
            '9007199254740992',
            '9999999999999999',
            '10000000000000000',
            '999999999999999999',
            '1000000000000000000',
            '9223372036854775807',
        ])('сохраняет допустимую цену %s без потери точности', (amountMinor) => {
            expect(schema.parse({ ...event, amountMinor }).amountMinor).toBe(amountMinor)
        })

        it.each([
            -1,
            1.5,
            Number.MAX_SAFE_INTEGER + 1,
            '5',
            '0000000000000000',
            '9007199254740991',
            '9007199254740990',
            '8999999999999999',
            '9223372036854775808',
            '9999999999999999999',
            '10000000000000000000',
            '-9007199254740992',
            '9007199254740992.5',
            '09007199254740992',
            '9007199254740992\n',
            '9007199254740992 ',
        ])('отклоняет цену вне согласованного представления %s', (amountMinor) => {
            expect(schema.safeParse({ ...event, amountMinor }).success).toBe(false)
        })
    })
})

describe('обязательный остаток в деталях события', () => {
    it('принимает полный ответ с остатком', () => {
        expect(eventViewSchema.parse(event).availability).toStrictEqual(event.availability)
    })

    it.each([undefined, null])(
        'отклоняет отсутствующий или null остаток: %s',
        async (availability) => {
            const client = createClient({
                fetch: async () =>
                    Response.json({ schemaVersion: 1, event: { ...event, availability } }),
            })
            const result = await getEvent({
                client,
                path: { locale: 'ru', sourceId: event.sourceId },
            })

            expect(result.data).toBeUndefined()
            expect(result.error).toHaveProperty('issues.0.errors.0.0.path', [
                'event',
                'availability',
            ])
        },
    )
})

describe('размер страницы каталога', () => {
    it.each([1, 2, 20, 30, 2_147_483_647])('принимает применённый размер %i', (pageSize) => {
        expect(
            eventCatalogPaginationSchema.parse({ page: 1, pageSize, totalItems: 0 }).pageSize,
        ).toBe(pageSize)
    })

    it.each([0, -1, 1.5, 2_147_483_648])('отклоняет недопустимый размер %s', (pageSize) => {
        expect(
            eventCatalogPaginationSchema.safeParse({ page: 1, pageSize, totalItems: 0 }).success,
        ).toBe(false)
    })

    it('передаёт клиентский page_size и читает его из ответа', async () => {
        let requestedUrl = ''
        const client = createClient({
            fetch: async (input) => {
                requestedUrl = input instanceof Request ? input.url : input.toString()
                return Response.json({
                    items: [],
                    filters: { cities: [], topics: [] },
                    pagination: { page: 2, pageSize: 3, totalItems: 0 },
                })
            },
        })
        const result = await listEvents({
            client,
            path: { locale: 'ru' },
            query: { page: 2, page_size: 3 },
        })

        expect(new URL(requestedUrl, 'http://localhost').searchParams.get('page_size')).toBe('3')
        expect(new URL(requestedUrl, 'http://localhost').searchParams.get('page')).toBe('2')
        expect(result.error).toBeUndefined()
        expect(result.data?.pagination.pageSize).toBe(3)
    })
})

describe('моки каталога и деталей', () => {
    it('штатный mock каталога соответствует response-схеме', async () => {
        const response = await getMockResponse({ url: '/api/v1/ru/events' })

        expect(response.status).toBe(200)
        expect(eventCatalogResponseSchema.safeParse(await response.json()).success).toBe(true)
    })

    it('listEvents возвращает данные штатного mock без ошибки валидации', async () => {
        const client = createClient({
            fetch: async () => getMockResponse({ url: '/api/v1/ru/events' }),
        })
        const result = await listEvents({ client, path: { locale: 'ru' } })

        expect(result.error).toBeUndefined()
        expect(result.data).toBeDefined()
    })

    it.each([0, 1, 42, 100, 999])('фабрика деталей соответствует схеме при seed=%i', (seed) => {
        const faker = new Faker({ locale: [en] })
        faker.seed(seed)
        faker.setDefaultRefDate('2026-01-01T00:00:00Z')
        const amounts = []

        for (let index = 0; index < 20; index += 1) {
            const value = fakeEventView({ faker })
            expect(eventViewSchema.safeParse(value).success).toBe(true)
            amounts.push(typeof value.amountMinor)
        }

        expect(amounts).toContain('number')
        expect(amounts).toContain('string')
    })
})

describe('структурированный локализованный контракт', () => {
    it.each(['body', 'programmeItems', 'city', 'topic', 'endsAt'])(
        'требует поле деталей %s',
        (field) => {
            const incomplete = Object.fromEntries(
                Object.entries(event).filter(([key]) => key !== field),
            )
            expect(eventViewSchema.safeParse(incomplete).success).toBe(false)
        },
    )

    it.each(['city', 'topic', 'endsAt'])('требует поле каталога %s', (field) => {
        const incomplete = Object.fromEntries(
            Object.entries(event).filter(([key]) => key !== field),
        )
        expect(eventCatalogItemSchema.safeParse(incomplete).success).toBe(false)
    })

    it('сохраняет null, [] и упорядоченные пункты без строковой программы', () => {
        for (const programmeItems of [
            null,
            [],
            [
                { id: 'late', startsAt: event.startsAt, title: '', description: '' },
                { id: 'early', startsAt: event.startsAt, title: 'Talk', description: null },
            ],
        ]) {
            const parsed = eventViewSchema.parse({ ...event, programmeItems })
            expect(parsed.programmeItems).toStrictEqual(programmeItems)

            for (const field of ['programme', 'titleEn', 'descriptionEn', 'translations']) {
                expect(parsed).not.toHaveProperty(field)
            }
        }
    })

    it('требует все поля пункта и оба варианта фильтров', () => {
        for (const field of ['id', 'startsAt', 'title', 'description']) {
            const complete = {
                id: 'talk',
                startsAt: event.startsAt,
                title: 'Talk',
                description: null,
            }
            const item = Object.fromEntries(
                Object.entries(complete).filter(([key]) => key !== field),
            )
            expect(eventViewSchema.safeParse({ ...event, programmeItems: [item] }).success).toBe(
                false,
            )
        }

        expect(
            eventCatalogResponseSchema.safeParse({
                items: [],
                pagination: { page: 1, pageSize: 20, totalItems: 0 },
            }).success,
        ).toBe(false)
        expect(eventViewSchema.safeParse({ ...event, city: { code: 'moscow' } }).success).toBe(
            false,
        )
    })
})

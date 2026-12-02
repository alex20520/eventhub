import type { Client } from '@repo/api/client'

import type { CancellationFinancial } from './codegen/types/CancellationFinancial'
import type { CancellationPayment } from './codegen/types/CancellationPayment'
import type { CancellationRefund } from './codegen/types/CancellationRefund'
import type { CancelRegistrationOptions } from './codegen/types/CancelRegistration'
import type { GetMyRegistrationPath } from './codegen/types/GetMyRegistration'
import type { GetMyRegistrationGroupPath } from './codegen/types/GetMyRegistrationGroup'
import type { ListMyRegistrationsPath } from './codegen/types/ListMyRegistrations'
import type { MyRegistrationItem } from './codegen/types/MyRegistrationItem'

import { readFileSync } from 'node:fs'

import {
    cancelRegistration,
    getMyRegistration,
    getMyRegistrationGroup,
    listMyRegistrations,
} from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, expectTypeOf, it, vi } from 'vitest'
import { parse } from 'yaml'
import { z, ZodError } from 'zod'

import { fakeMyRegistrationEvent } from './codegen/faker/createMyRegistrationEvent'
import { fakeMyRegistrationGroup } from './codegen/faker/createMyRegistrationGroup'
import { fakeMyRegistrationItem } from './codegen/faker/createMyRegistrationItem'
import { fakeRegistrationCancellation } from './codegen/faker/createRegistrationCancellation'
import { getMyRegistrationGroupPathSchema } from './codegen/schemas/getMyRegistrationGroupSchema'
import { getMyRegistrationPathSchema } from './codegen/schemas/getMyRegistrationSchema'
import { listMyRegistrationsPathSchema } from './codegen/schemas/listMyRegistrationsSchema'

const registrationId = '00000000-0000-4000-8000-000000000001'
const groupId = '00000000-0000-4000-8000-000000000002'
const amountMinor = '9007199254740993'
const timestamp = '2030-01-01T10:00:00.123456+00:00'
const cancellation = fakeRegistrationCancellation(
    {},
    {
        registrationId,
        groupId,
        cancelledAt: timestamp,
        status: 'cancelled',
    },
)
const payment: CancellationPayment = {
    paymentId: '00000000-0000-4000-8000-000000000003',
    status: 'succeeded',
    amountMinor,
    currency: 'RUB',
    capturedAt: timestamp,
    accountedAt: timestamp,
    signedSuccessReceivedAt: timestamp,
    reviewStatus: 'not_required',
}
const refund: CancellationRefund = {
    refundId: '00000000-0000-4000-8000-000000000004',
    paymentId: payment.paymentId,
    status: 'reserved',
    reason: 'cancelled_share',
    amountMinor,
    currency: 'RUB',
}
const item = fakeMyRegistrationItem(
    {},
    {
        registrationId,
        groupId,
        isGroupAuthor: true,
        status: 'cancelled',
        amountMinor,
        currency: 'RUB',
        event: fakeMyRegistrationEvent({}, { lastReschedule: null }),
        cancellation,
        financial: {
            status: 'refund_pending',
            reason: null,
            payments: [payment],
            refunds: [refund],
        },
        payment: [payment],
        refund: [refund],
        actions: {
            cancel: {
                allowed: false,
                reason: 'cancelled',
                cutoffAt: timestamp,
                financialConsequence: null,
            },
            pay: null,
        },
    },
)

const reads = [
    {
        operationId: 'listMyRegistrations',
        path: '/api/v1/{locale}/me/registrations',
        suffix: '/me/registrations?page=2&page_size=5&period=all',
        pathSchema: listMyRegistrationsPathSchema,
        call: async (client: Client, locale: 'en' | 'ru') =>
            listMyRegistrations({
                client,
                path: { locale },
                query: { page: 2, page_size: 5, period: 'all' },
            }),
        payload: (value: MyRegistrationItem) => ({
            items: [value],
            pagination: { page: 2, pageSize: 5, totalItems: 6 },
        }),
    },
    {
        operationId: 'getMyRegistration',
        path: '/api/v1/{locale}/me/registrations/{registrationId}',
        suffix: `/me/registrations/${registrationId}`,
        pathSchema: getMyRegistrationPathSchema,
        call: async (client: Client, locale: 'en' | 'ru') =>
            getMyRegistration({
                client,
                path: { locale, registrationId },
            }),
        payload: (value: MyRegistrationItem) => ({ registration: value }),
    },
    {
        operationId: 'getMyRegistrationGroup',
        path: '/api/v1/{locale}/me/registration-groups/{groupId}',
        suffix: `/me/registration-groups/${groupId}`,
        pathSchema: getMyRegistrationGroupPathSchema,
        call: async (client: Client, locale: 'en' | 'ru') =>
            getMyRegistrationGroup({
                client,
                path: { locale, groupId },
            }),
        payload: (value: MyRegistrationItem) => ({
            group: fakeMyRegistrationGroup(
                {},
                {
                    groupId,
                    isGroupAuthor: true,
                    eventId: value.eventId,
                    event: value.event,
                    amountMinor,
                    currency: 'RUB',
                    seats: [
                        {
                            registrationId,
                            participant: value.participant,
                            status: value.status,
                            holdExpiresAt: value.holdExpiresAt,
                            amountMinor: value.amountMinor,
                            currency: value.currency,
                            cancellation: value.cancellation,
                            financial: value.financial,
                            payment: value.payment,
                            refund: value.refund,
                            actions: value.actions,
                        },
                    ],
                },
            ),
        }),
    },
]

const operations = [
    ...reads.map((read) => ({
        ...read,
        method: 'get',
        statuses: read.operationId === 'listMyRegistrations' ? [200, 401, 422] : [200, 401, 404],
    })),
    {
        operationId: 'cancelRegistration',
        method: 'post',
        path: '/api/v1/registrations/{registrationId}/cancellation',
        statuses: [200, 401, 404, 409, 422],
        call: async (client: Client) => cancelRegistration({ client, path: { registrationId } }),
    },
]

describe('Контракт кабинета между Symfony OpenAPI и SDK', () => {
    // make api-check сверяет этот экспорт с Symfony и проверяет реальные HTTP-ответы.
    const document = z
        .object({
            paths: z.record(z.string(), z.record(z.string(), z.unknown())),
            components: z.object({ securitySchemes: z.object({ bearerAuth: z.unknown() }) }),
        })
        .parse(parse(readFileSync(new URL('bundled.yaml', import.meta.url), 'utf8')))
    const operationSchema = z.object({
        operationId: z.string(),
        security: z.unknown(),
        requestBody: z.unknown().optional(),
        parameters: z.array(
            z.looseObject({ name: z.string(), in: z.string(), schema: z.unknown() }),
        ),
        responses: z.record(z.string(), z.unknown()),
    })

    it('публикует необязательный ключ отмены длиной до 200 символов', () => {
        const spec = operationSchema.parse(
            document.paths['/api/v1/registrations/{registrationId}/cancellation']?.post,
        )
        expect(
            spec.parameters.find((parameter) => parameter.name === 'Idempotency-Key'),
        ).toMatchObject({
            name: 'Idempotency-Key',
            in: 'header',
            required: false,
            schema: { type: 'string', maxLength: 200 },
        })
    })

    it.each(operations)(
        '$operationId: метод, Bearer, ответы и отсутствие тела в экспорте Symfony',
        (operation) => {
            const spec = operationSchema.parse(document.paths[operation.path]?.[operation.method])
            expect(spec.operationId).toBe(operation.operationId)
            expect(spec.security).toStrictEqual([{ bearerAuth: [] }])
            expect(document.components.securitySchemes.bearerAuth).toMatchObject({
                type: 'http',
                scheme: 'bearer',
            })
            expect(spec.requestBody).toBeUndefined()
            expect(Object.keys(spec.responses).map(Number)).toStrictEqual(operation.statuses)

            for (const response of Object.values(spec.responses)) {
                expect(response).toHaveProperty('headers.Cache-Control.schema.enum', ['no-store'])
            }
        },
    )

    it.each(reads)('$operationId: обязательная локаль пути без default и query locale', (read) => {
        const { parameters } = operationSchema.parse(document.paths[read.path]?.get)
        const localeParameter = parameters.find((parameter) => parameter.name === 'locale')
        expect(localeParameter).toMatchObject({
            in: 'path',
            required: true,
            schema: { enum: ['ru', 'en'] },
        })
        expect(localeParameter?.schema).not.toHaveProperty('default')
        expect(
            parameters
                .filter((parameter) => parameter.in === 'query')
                .map((parameter) => parameter.name),
        ).toStrictEqual(
            read.operationId === 'listMyRegistrations' ? ['page', 'page_size', 'period'] : [],
        )

        for (const locale of [undefined, '', 'de']) {
            expect(read.pathSchema.safeParse({ locale, registrationId, groupId }).success).toBe(
                false,
            )
        }

        expect(document.paths[read.path.replace('/{locale}', '')]).toBeUndefined()
    })

    it('сохраняет обязательную ru/en локаль и запрет тела в публичных типах', () => {
        expectTypeOf<ListMyRegistrationsPath>().toEqualTypeOf<{ locale: 'en' | 'ru' }>()
        expectTypeOf<GetMyRegistrationPath>().toEqualTypeOf<{
            locale: 'en' | 'ru'
            registrationId: string
        }>()
        expectTypeOf<GetMyRegistrationGroupPath>().toEqualTypeOf<{
            groupId: string
            locale: 'en' | 'ru'
        }>()
        expectTypeOf<CancelRegistrationOptions['body']>().toEqualTypeOf<undefined>()
    })

    describe.each(reads)('$operationId', (read) => {
        it.each(['ru', 'en'] as const)(
            'передаёт GET с Bearer и локалью %s; сохраняет точные суммы и отдельные статусы',
            async (locale) => {
                const payload = read.payload(item)
                const response = Response.json(payload, {
                    headers: { 'Cache-Control': 'no-store' },
                })
                const fetch = vi.fn<typeof globalThis.fetch>().mockResolvedValue(response)
                const client = createClient({
                    baseUrl: 'https://api.example.test/',
                    headers: { Authorization: 'Bearer session-token' },
                    fetch,
                })
                const result = await read.call(client, locale)

                expect(fetch).toHaveBeenCalledTimes(1)
                expect(fetch.mock.calls[0]?.[0]).toBe(
                    `https://api.example.test/api/v1/${locale}${read.suffix}`,
                )
                const init = fetch.mock.calls[0]?.[1]
                expect(init?.method).toBe('GET')
                expect(init?.body).toBeUndefined()
                expect(new Headers(init?.headers).get('authorization')).toBe('Bearer session-token')
                expect(result.error).toBeUndefined()
                expect(result.data).toStrictEqual(payload)
                expect(result.response).toBe(response)
                expect(result.response?.headers.get('cache-control')).toBe('no-store')
            },
        )
    })

    it.each([
        ['not_required', 'unpaid', [], []],
        [
            'awaiting_reconciliation',
            null,
            [
                {
                    ...payment,
                    status: 'uncertain',
                    capturedAt: null,
                    accountedAt: null,
                    signedSuccessReceivedAt: null,
                    reviewStatus: 'open',
                },
            ],
            [],
        ],
        ['no_refund', 'less_than_24_hours', [payment], []],
        ['refund_pending', null, [payment], [refund]],
        ['refunded', null, [payment], [{ ...refund, status: 'succeeded' }]],
        ['refund_failed', null, [payment], [{ ...refund, status: 'failed' }]],
    ] satisfies [
        CancellationFinancial['status'],
        CancellationFinancial['reason'],
        CancellationPayment[],
        CancellationRefund[],
    ][])(
        'не смешивает cancelled с финансовым состоянием %s',
        async (status, reason, payments, refunds) => {
            const registration = {
                ...item,
                financial: { status, reason, payments, refunds },
                payment: payments.length > 0 ? payments : null,
                refund: refunds.length > 0 ? refunds : null,
            }
            const result = await getMyRegistration({
                client: createClient({ fetch: async () => Response.json({ registration }) }),
                path: { locale: 'ru', registrationId },
            })
            expect(result.error).toBeUndefined()
            expect(result.data).toStrictEqual({ registration })
        },
    )

    it.each([Number.MAX_SAFE_INTEGER + 1, -1, '-1', '1.5', 'abc'])(
        'отклоняет неточную или неверную сумму %s в месте, платеже и возврате',
        async (amount) => {
            for (const registration of [
                { ...item, amountMinor: amount },
                { ...item, payment: [{ ...payment, amountMinor: amount }] },
                { ...item, refund: [{ ...refund, amountMinor: amount }] },
                {
                    ...item,
                    financial: {
                        ...item.financial,
                        payments: [{ ...payment, amountMinor: amount }],
                    },
                },
            ]) {
                const result = await getMyRegistration({
                    client: createClient({ fetch: async () => Response.json({ registration }) }),
                    path: { locale: 'en', registrationId },
                })
                expect(result.data).toBeUndefined()
                expect(result.error).toBeInstanceOf(ZodError)
            }
        },
    )

    describe.each(operations)('$operationId: отказы', (operation) => {
        const errors = [
            [401, 'unauthorized', {}],
            [
                404,
                operation.operationId === 'getMyRegistrationGroup'
                    ? 'registration_group_not_found'
                    : 'registration_not_found',
                {},
            ],
            [409, 'cancellation_closed', {}],
            [409, 'registration_not_cancellable', { reason: 'expired' }],
            [409, 'idempotency_key_conflict', {}],
            [
                422,
                operation.operationId === 'listMyRegistrations'
                    ? 'invalid_registration_query'
                    : 'invalid_cancellation_request',
                {},
            ],
        ] as const

        it.each(errors.filter(([status]) => operation.statuses.includes(status)))(
            'сохраняет HTTP %i %s, details и заголовки',
            async (status, code, details) => {
                const error = {
                    error: { code, message: 'Rejected', requestId: 'request-contract', details },
                }
                const response = Response.json(error, {
                    status,
                    headers: {
                        'Cache-Control': 'no-store',
                        ...(status === 401 ? { 'WWW-Authenticate': 'Bearer' } : {}),
                    },
                })
                const result = await operation.call(
                    createClient({ fetch: async () => response }),
                    'ru',
                )
                expect(result.data).toBeUndefined()
                expect(result.error).toStrictEqual(error)
                expect(result.response).toBe(response)
                expect(result.response?.headers.get('cache-control')).toBe('no-store')
                expect(result.response?.headers.get('www-authenticate')).toBe(
                    status === 401 ? 'Bearer' : null,
                )
            },
        )

        it('отклоняет некорректный ErrorResponse вместо успешного разбора', async () => {
            const result = await operation.call(
                createClient({
                    fetch: async () =>
                        Response.json({ error: { code: 'unauthorized' } }, { status: 401 }),
                }),
                'en',
            )
            expect(result.data).toBeUndefined()
            expect(result.error).toBeInstanceOf(ZodError)
        })
    })
})

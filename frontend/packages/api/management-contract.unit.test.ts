import type { Client } from '@repo/api/client'

import { readFileSync } from 'node:fs'

import {
    exportAdminParticipants,
    exportOrganizerParticipants,
    getEmployeeOccupancySummary,
    getRegistrationHistory,
    listAdminEvents,
    listAdminParticipants,
    listOrganizerEvents,
    listOrganizerParticipants,
} from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, it, vi } from 'vitest'
import { parse } from 'yaml'
import { z, ZodError } from 'zod'

import { fakeMyRegistrationItem } from '~/packages/api/codegen/faker/createMyRegistrationItem'
import { getRegistrationHistoryQuerySchema } from '~/packages/api/codegen/schemas/getRegistrationHistorySchema'

const sourceId = 'event/тест 30'
const registrationId = '00000000-0000-4000-8000-000000000001'
const timestamp = '2030-01-01T10:00:00.123456+00:00'
const amountMinor = '9007199254740993'
const pagination = { page: 2, pageSize: 5, totalItems: 6 }
const pageQuery = { page: 2, page_size: 5, locale: 'en' } as const
const participantQuery = { ...pageQuery, status: 'confirmed,pending_payment' }
const event = {
    eventId: sourceId,
    title: 'Рабочее событие',
    startsAt: timestamp,
    endsAt: null,
    timezone: 'Europe/Moscow',
    published: false,
    capacity: 0,
    occupiedSeats: 1,
    availability: {
        availableSeats: 0,
        canRegister: false,
        reason: 'capacity_conflict',
        calculatedAt: timestamp,
    },
    warning: { code: 'capacity_conflict', capacity: 0, occupiedSeats: 1 },
    features: { occupancySummaryAvailable: false },
}
const payment = {
    paymentId: '00000000-0000-4000-8000-000000000003',
    status: 'succeeded',
    amountMinor,
    currency: 'RUB',
    capturedAt: timestamp,
    accountedAt: timestamp,
    signedSuccessReceivedAt: timestamp,
    reviewStatus: 'not_required',
} as const
const refund = {
    refundId: '00000000-0000-4000-8000-000000000004',
    paymentId: payment.paymentId,
    status: 'reserved',
    reason: 'cancelled_share',
    amountMinor,
    currency: 'RUB',
} as const
const financial = {
    status: 'refund_pending',
    reason: null,
    payments: [payment],
    refunds: [refund],
} as const
const participant = {
    registrationId,
    groupId: '00000000-0000-4000-8000-000000000002',
    eventId: sourceId,
    participantName: 'Иван "Тест; участник"',
    participantEmail: 'participant@example.test',
    status: 'cancelled',
    createdAt: timestamp,
    holdExpiresAt: null,
    amountMinor,
    currency: 'RUB',
    financial,
    payment: [payment],
    refund: [refund],
    actions: { cancel: null },
}
const participants = { event, pagination, calculatedAt: timestamp, items: [participant] }
const history = {
    registration: fakeMyRegistrationItem(
        {},
        {
            registrationId,
            amountMinor,
            cancellation: null,
            financial: { ...financial, payments: [payment], refunds: [refund] },
            payment: [payment],
            refund: [refund],
        },
    ),
    pagination,
    timeline: [
        {
            kind: 'payment',
            historyId: 'payment:one',
            occurredAt: timestamp,
            operationId: payment.paymentId,
            fromStatus: 'pending',
            toStatus: 'succeeded',
            actorId: null,
            capturedAt: timestamp,
            receivedAt: '2030-01-01T10:01:00+00:00',
            amountMinor,
            reason: null,
        },
    ],
}

const jsonOperations = [
    ...[
        { operationId: 'listOrganizerEvents', scope: 'organizer', call: listOrganizerEvents },
        { operationId: 'listAdminEvents', scope: 'admin', call: listAdminEvents },
    ].map(({ operationId, scope, call }) => ({
        operationId,
        path: `/api/v1/${scope}/events`,
        query: pageQuery,
        errors: [401, 403, 422],
        payload: { pagination, items: [event] },
        call: (client: Client) => call({ client, query: pageQuery }),
    })),
    ...[
        {
            operationId: 'listOrganizerParticipants',
            scope: 'organizer',
            call: listOrganizerParticipants,
        },
        { operationId: 'listAdminParticipants', scope: 'admin', call: listAdminParticipants },
    ].map(({ operationId, scope, call }) => ({
        operationId,
        path: `/api/v1/${scope}/events/{sourceId}/participants`,
        query: participantQuery,
        errors: [401, 403, 404, 422],
        payload: participants,
        call: (client: Client) => call({ client, path: { sourceId }, query: participantQuery }),
    })),
    {
        operationId: 'getRegistrationHistory',
        path: '/api/v1/admin/registrations/{registrationId}/history',
        query: pageQuery,
        errors: [401, 403, 404, 422],
        payload: history,
        call: (client: Client) =>
            getRegistrationHistory({ client, path: { registrationId }, query: pageQuery }),
    },
    {
        operationId: 'getEmployeeOccupancySummary',
        path: '/api/v1/events/{sourceId}/occupancy-summary',
        query: {},
        errors: [401, 403, 404],
        payload: {
            eventId: sourceId,
            capacity: 0,
            confirmedSeats: 1,
            heldSeats: 0,
            occupiedSeats: 1,
            availableSeats: 0,
            capacityConflict: true,
            calculatedAt: timestamp,
        },
        call: (client: Client) => getEmployeeOccupancySummary({ client, path: { sourceId } }),
    },
]
const exports = [
    {
        operationId: 'exportOrganizerParticipants',
        scope: 'organizer',
        download: exportOrganizerParticipants,
    },
    { operationId: 'exportAdminParticipants', scope: 'admin', download: exportAdminParticipants },
].map(({ operationId, scope, download }) => ({
    operationId,
    path: `/api/v1/${scope}/events/{sourceId}/participants/export`,
    query: { status: 'confirmed,pending_payment' },
    errors: [401, 403, 404, 409, 422, 429, 503],
    download,
    call: (client: Client) =>
        download({ client, path: { sourceId }, query: { status: 'confirmed,pending_payment' } }),
}))
const operations = [...jsonOperations, ...exports]
const errorCodes = new Map([
    [401, 'unauthorized'],
    [403, 'forbidden'],
    [404, 'event_not_found'],
    [409, 'export_in_progress'],
    [422, 'invalid_management_query'],
    [429, 'rate_limited'],
    [503, 'export_unavailable'],
])

describe('Рабочий контракт Symfony OpenAPI и общего SDK', () => {
    const document = z
        .object({
            paths: z.record(
                z.string(),
                z.object({
                    get: z
                        .object({
                            operationId: z.string(),
                            security: z.unknown(),
                            parameters: z
                                .array(z.looseObject({ name: z.string(), in: z.string() }))
                                .default([]),
                            responses: z.record(z.string(), z.unknown()),
                        })
                        .optional(),
                }),
            ),
            components: z.object({ securitySchemes: z.object({ bearerAuth: z.unknown() }) }),
        })
        .parse(parse(readFileSync(new URL('bundled.yaml', import.meta.url), 'utf8')))

    it.each(operations)('$operationId: operationId, Bearer, query и ошибки', (operation) => {
        const spec = document.paths[operation.path]?.get
        expect(spec?.operationId).toBe(operation.operationId)
        expect(spec?.security).toStrictEqual([{ bearerAuth: [] }])
        expect(document.components.securitySchemes.bearerAuth).toMatchObject({
            type: 'http',
            scheme: 'bearer',
        })
        expect(
            spec?.parameters
                .filter(({ in: location }) => location === 'query')
                .map(({ name }) => name)
                .sort(),
        ).toStrictEqual(Object.keys(operation.query).sort())
        expect(Object.keys(spec?.responses ?? {}).map(Number)).toStrictEqual([
            200,
            ...operation.errors,
        ])
        for (const status of operation.errors) {
            expect(spec?.responses[status]).toHaveProperty(
                'content.application/json.schema.$ref',
                '#/components/schemas/ErrorResponse',
            )
        }
    })

    it.each(['page', 'page_size'])(
        'getRegistrationHistory: границы %s в OpenAPI и SDK',
        (parameter) => {
            const spec = document.paths['/api/v1/admin/registrations/{registrationId}/history']?.get
            expect(spec?.parameters.find(({ name }) => name === parameter)).toMatchObject({
                schema: { type: 'integer', minimum: 1, maximum: 2147483647 },
            })
            expect(
                getRegistrationHistoryQuerySchema.safeParse({ [parameter]: 2147483647 }).success,
            ).toBe(true)
            expect(
                getRegistrationHistoryQuerySchema.safeParse({ [parameter]: 2147483648 }).success,
            ).toBe(false)
        },
    )

    it.each(exports)('$operationId: файловый ответ без пагинации', (operation) => {
        const spec = document.paths[operation.path]?.get
        expect(spec?.responses[200]).toHaveProperty('content.text/csv.schema', {
            type: 'string',
            format: 'binary',
        })
        expect(spec?.responses[200]).toHaveProperty('headers.Content-Disposition')
        expect(spec?.responses[200]).toHaveProperty('headers.Cache-Control')
        expect(spec?.parameters.find(({ name }) => name === 'status')).toMatchObject({
            schema: { default: 'confirmed' },
        })
    })

    it.each(jsonOperations)(
        '$operationId: GET, Bearer, путь, query и точный JSON',
        async (operation) => {
            const response = Response.json(operation.payload, {
                headers: { 'Cache-Control': 'private, no-store' },
            })
            const fetch = vi.fn<typeof globalThis.fetch>().mockResolvedValue(response)
            const result = await operation.call(
                createClient({
                    baseUrl: 'https://api.example.test/',
                    headers: { Authorization: 'Bearer management-session' },
                    fetch,
                }),
            )

            expect(fetch).toHaveBeenCalledTimes(1)
            const [input, init] = fetch.mock.calls[0]!
            const url = new URL(String(input))
            expect(url.origin + url.pathname).toBe(
                `https://api.example.test${operation.path.replace('{sourceId}', encodeURIComponent(sourceId)).replace('{registrationId}', registrationId)}`,
            )
            expect(Object.fromEntries(url.searchParams)).toStrictEqual(
                Object.fromEntries(
                    Object.entries(operation.query).map(([name, value]) => [name, String(value)]),
                ),
            )
            expect(init?.method).toBe('GET')
            expect(init?.body).toBeUndefined()
            expect(new Headers(init?.headers).get('authorization')).toBe(
                'Bearer management-session',
            )
            expect(result.error).toBeUndefined()
            expect(result.data).toStrictEqual(operation.payload)
            expect(result.response).toBe(response)
        },
    )

    describe.each(operations)('$operationId: JSON-отказы', (operation) => {
        it.each(operation.errors)(
            'сохраняет ошибку HTTP %i без успешных данных',
            async (status) => {
                let code = errorCodes.get(status)
                if (operation.operationId === 'getRegistrationHistory' && status === 404) {
                    code = 'registration_not_found'
                }
                if (operation.operationId === 'getEmployeeOccupancySummary') {
                    if (status === 403) code = 'feature_access_denied'
                    if (status === 404) code = 'feature_not_available'
                }
                const error = {
                    error: {
                        code,
                        message: 'Запрос отклонён',
                        requestId: 'management-contract',
                        details: { reason: 'test' },
                    },
                }
                const response = Response.json(error, {
                    status,
                    headers: { 'Cache-Control': 'private, no-store' },
                })
                const result = await operation.call(createClient({ fetch: async () => response }))

                expect(result.data).toBeUndefined()
                expect(result.error).toStrictEqual(error)
                expect(result.response).toBe(response)
                expect(result.response?.status).toBe(status)
                expect(result.response?.headers.get('cache-control')).toBe('private, no-store')
            },
        )

        it('валидирует ErrorResponse', async () => {
            const result = await operation.call(
                createClient({
                    fetch: async () =>
                        Response.json({ error: { code: 'unauthorized' } }, { status: 401 }),
                }),
            )
            expect(result.data).toBeUndefined()
            expect(result.error).toBeInstanceOf(ZodError)
        })
    })

    describe.each([
        { operationId: 'listOrganizerParticipants', call: listOrganizerParticipants },
        { operationId: 'listAdminParticipants', call: listAdminParticipants },
    ])('$operationId: цена места', ({ call }) => {
        it.each([0, Number.MAX_SAFE_INTEGER, amountMinor, '9223372036854775807'])(
            'сохраняет число либо десятичную строку %s',
            async (amount) => {
                const result = await call({
                    client: createClient({
                        fetch: async () =>
                            Response.json({
                                ...participants,
                                items: [{ ...participant, amountMinor: amount }],
                            }),
                    }),
                    path: { sourceId },
                })
                expect(result.error).toBeUndefined()
                expect(result.data?.items[0]?.amountMinor).toBe(amount)
            },
        )

        it('отклоняет сумму в неточном JSON-числе', async () => {
            const result = await call({
                client: createClient({
                    fetch: async () =>
                        Response.json({
                            ...participants,
                            items: [{ ...participant, amountMinor: Number.MAX_SAFE_INTEGER + 1 }],
                        }),
                }),
                path: { sourceId },
            })
            expect(result.data).toBeUndefined()
            expect(result.error).toBeInstanceOf(ZodError)
        })
    })

    describe.each(exports)('$operationId: CSV', ({ download, path }) => {
        it.each([undefined, 'all', 'confirmed,pending_payment'])(
            'читает файл без изменения байтов при status=%s',
            async (status) => {
                const csv =
                    'e-mail;имя;дата записи;статус записи\r\nparticipant@example.test;"Иван ""Тест; участник""";01.01.2030 13:00;confirmed\r\n'
                const bytes = new TextEncoder().encode(csv)
                const response = new Response(bytes, {
                    headers: {
                        'Content-Type': 'text/csv; charset=UTF-8',
                        'Content-Disposition': 'attachment; filename="participants.csv"',
                        'Content-Length': String(bytes.byteLength),
                        'Cache-Control': 'private, no-store',
                    },
                })
                const fetch = vi.fn<typeof globalThis.fetch>().mockResolvedValue(response)
                const result = await download({
                    client: createClient({ baseUrl: 'https://api.example.test', fetch }),
                    path: { sourceId },
                    query: status === undefined ? undefined : { status },
                    headers: { Authorization: 'Bearer export-session' },
                })
                const [input, init] = fetch.mock.calls[0]!
                const url = new URL(String(input))
                expect(url.pathname).toBe(path.replace('{sourceId}', encodeURIComponent(sourceId)))
                expect([...url.searchParams]).toStrictEqual(
                    status === undefined ? [] : [['status', status]],
                )
                expect(init?.method).toBe('GET')
                expect(new Headers(init?.headers).get('authorization')).toBe(
                    'Bearer export-session',
                )
                expect(result.error).toBeUndefined()
                expect(result.data).toBeInstanceOf(ReadableStream)
                expect(result.response?.headers.get('content-disposition')).toBe(
                    'attachment; filename="participants.csv"',
                )
                expect(result.response?.headers.get('content-type')).toBe('text/csv; charset=UTF-8')
                expect(result.response?.headers.get('cache-control')).toBe('private, no-store')
                expect(new Uint8Array(await new Response(result.data).arrayBuffer())).toStrictEqual(
                    bytes,
                )
            },
        )

        it('throwOnError выбрасывает JSON-отказ вместо файла', async () => {
            const error = {
                error: {
                    code: 'forbidden',
                    message: 'Нет доступа',
                    requestId: 'export-denied',
                    details: {},
                },
            }
            await expect(
                download({
                    client: createClient({
                        fetch: async () => Response.json(error, { status: 403 }),
                    }),
                    path: { sourceId },
                    throwOnError: true,
                }),
            ).rejects.toStrictEqual(error)
        })
    })
})

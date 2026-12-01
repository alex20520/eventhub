import { cancelRegistration, createRegistrationGroup } from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, it } from 'vitest'

import { eventViewSchema } from './codegen/schemas/eventViewSchema'
import { registrationCreateRequestSchema } from './codegen/schemas/registrationCreateRequestSchema'

const participant = { name: 'Participant', email: 'member@example.org' }
const body = { eventId: 'event', participants: [participant] }

describe('Контракт регистрации в SDK', () => {
    it('повторяет отмену без тела с ключом, сохраняя снимок и обновляя только возврат', async () => {
        const registrationId = '00000000-0000-4000-8000-000000000001'
        const cancellation = {
            cancellationId: '00000000-0000-4000-8000-000000000002',
            registrationId,
            groupId: '00000000-0000-4000-8000-000000000003',
            status: 'cancelled',
            cancelledAt: '2030-01-01T10:00:00.123456+00:00',
            actorId: '00000000-0000-4000-8000-000000000004',
            startsAtAtCancellation: '2030-01-03T10:00:00+00:00',
            refundWindow: 'at_or_before_24h',
        }
        const refund = {
            refundId: '00000000-0000-4000-8000-000000000005',
            paymentId: '00000000-0000-4000-8000-000000000006',
            status: 'reserved',
            reason: 'cancelled_share',
            amountMinor: '9007199254740992',
            currency: 'RUB',
        }
        const financial = {
            status: 'refund_pending',
            reason: null,
            payments: [],
            refunds: [refund],
        }
        let requests = 0
        const client = createClient({
            fetch: async (url, init) => {
                expect(String(url)).toContain(
                    `/api/v1/registrations/${registrationId}/cancellation`,
                )
                expect(init?.method).toBe('POST')
                expect(init?.body).toBeUndefined()
                const headers = new Headers(init?.headers)
                expect(headers.get('authorization')).toBe('Bearer token')
                expect(headers.get('idempotency-key')).toBe('cancel-key')
                const settled = requests++ > 0
                const refunds = [{ ...refund, status: settled ? 'succeeded' : 'reserved' }]
                return Response.json(
                    {
                        cancellation,
                        refunds,
                        financial: {
                            ...financial,
                            status: settled ? 'refunded' : 'refund_pending',
                            refunds,
                        },
                    },
                    { headers: { 'Cache-Control': 'no-store' } },
                )
            },
        })
        const options = {
            client,
            path: { registrationId },
            headers: { Authorization: 'Bearer token', 'Idempotency-Key': 'cancel-key' },
        }
        const first = await cancelRegistration(options)
        const repeated = await cancelRegistration(options)

        expect(first.error).toBeUndefined()
        expect(repeated.error).toBeUndefined()
        expect(first.data).toStrictEqual({ cancellation, refunds: [refund], financial })
        expect(repeated.data).toStrictEqual({
            cancellation,
            refunds: [{ ...refund, status: 'succeeded' }],
            financial: {
                ...financial,
                status: 'refunded',
                refunds: [{ ...refund, status: 'succeeded' }],
            },
        })
        expect(repeated.response?.headers.get('cache-control')).toBe('no-store')
    })

    it.each([
        { status: 409, code: 'no_seats', details: { available: 1 } },
        { status: 409, code: 'representative_limit_exceeded', details: { limit: 5, remaining: 1 } },
        { status: 429, code: 'rate_limited', details: { retry_after: 10 } },
        {
            status: 409,
            code: 'already_registered',
            details: { emails: ['"team@office"@example.org'], futureField: true },
        },
        {
            status: 409,
            code: 'registration_not_open',
            details: { registration_opens_at: '2030-01-01T10:00:00+03:00' },
        },
    ])('сохраняет данные ошибки $code и HTTP-заголовки', async ({ code, details, status }) => {
        const error = { code, message: 'Rejected', requestId: 'request-one', details }
        const client = createClient({
            fetch: async (_url, init) => {
                const headers = new Headers(init?.headers)
                expect(headers.get('authorization')).toBe('Bearer token')
                expect(headers.get('idempotency-key')).toBe('retry-key')
                return Response.json(
                    { error },
                    { status, headers: status === 429 ? { 'Retry-After': '10' } : {} },
                )
            },
        })
        const result = await createRegistrationGroup({
            client,
            body,
            headers: { Authorization: 'Bearer token', 'Idempotency-Key': 'retry-key' },
        })

        expect(result.error).toStrictEqual({ error })
        expect(result.response?.status).toBe(status)
        expect(result.response?.headers.get('retry-after')).toBe(status === 429 ? '10' : null)
    })

    it('принимает дополнительные поля доступности события', () => {
        const date = '2030-01-01T10:00:00Z'
        const event = {
            sourceId: 'event',
            title: 'Event',
            description: '',
            programmeItems: null,
            body: '',
            endsAt: null,
            city: null,
            topic: null,
            amountMinor: 0,
            currency: null,
            registrationOpensAt: null,
            startsAt: date,
            timezone: 'UTC',
            capacity: 1,
            availability: {
                availableSeats: 1,
                canRegister: true,
                reason: null,
                calculatedAt: date,
                newField: true,
            },
        }
        expect(eventViewSchema.safeParse(event).success).toBe(true)
    })

    it('запрещает лишние поля заявки и участника', () => {
        expect(registrationCreateRequestSchema.safeParse({ ...body, extra: true }).success).toBe(
            false,
        )
        expect(
            registrationCreateRequestSchema.safeParse({
                ...body,
                participants: [{ ...participant, extra: true }],
            }).success,
        ).toBe(false)
    })

    it('принимает адрес с внешними пробелами для нормализации сервером', () => {
        expect(
            registrationCreateRequestSchema.safeParse({
                ...body,
                participants: [{ ...participant, email: `  ${participant.email}  ` }],
            }).success,
        ).toBe(true)
    })

    it.each([
        { ...body, eventId: 'event\0suffix' },
        { ...body, participants: [{ ...participant, name: 'First\0Last' }] },
        { ...body, participants: [{ ...participant, email: 'team\0office@example.org' }] },
        { ...body, participants: [{ ...participant, email: '"team\0office"@example.org' }] },
        { ...body, participants: [{ ...participant, email: 'team@example.org\0' }] },
    ])('отклоняет нулевой байт в идентификаторе события, имени или email', (request) => {
        expect(registrationCreateRequestSchema.safeParse(request).success).toBe(false)
    })

    it.each([
        ['  "team@office"@example.org  ', true],
        ['""@example.org', false],
        ['user@[IPv6:2001:db8::1]', false],
        ['"team office"@example.org', false],
        ['юзер@example.org', false],
        [`${'a'.repeat(65)}@example.org`, false],
        [`a@${'b'.repeat(64)}.org`, false],
        ['a@123.456', false],
        ['a@foo--bar.org', true],
        ['a@xn--e1afmkfd.xn--p1ai', true],
        ['\u00A0member@example.org\u00A0', false],
        ['\fmember@example.org\f', false],
        ['\uFEFFmember@example.org\uFEFF', false],
        ['\tmember@example.org\r\n', true],
        ['\vmember@example.org\v', true],
        ['team..office@example.org', false],
        ['team@example', false],
    ])('согласует проверку адреса %s с сервером', (email, accepted) => {
        expect(
            registrationCreateRequestSchema.safeParse({
                ...body,
                participants: [{ ...participant, email }],
            }).success,
        ).toBe(accepted)
    })
})

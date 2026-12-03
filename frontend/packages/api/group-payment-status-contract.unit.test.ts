import { getGroupPaymentStatus } from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, it } from 'vitest'

import { groupPaymentStatusResponseSchema } from './codegen/schemas/groupPaymentStatusResponseSchema'

const groupId = '2c1f0f37-45f2-4b1d-8a38-2e1f6a6f0a11'
const path = { groupId }

function statusResponse(overrides: Record<string, unknown> = {}) {
    return {
        groupId,
        eventId: '42',
        paymentVersion: 1,
        amountMinor: 19_800,
        currency: 'RUB',
        holdExpiresAt: '2026-11-30T12:15:00+03:00',
        seats: [
            {
                registrationId: '6a1f0f37-45f2-4b1d-8a38-2e1f6a6f0a31',
                status: 'pending_payment',
                effectiveStatus: 'pending_payment',
                amountMinor: 9900,
                currency: 'RUB',
            },
            {
                registrationId: '6a1f0f37-45f2-4b1d-8a38-2e1f6a6f0a32',
                status: 'pending_payment',
                effectiveStatus: 'pending_payment',
                amountMinor: 9900,
                currency: 'RUB',
            },
        ],
        payment: {
            paymentId: '7b2f4f3e-0d5a-4c66-9f70-3a9f7d5e1b22',
            paymentVersion: 1,
            attemptNumber: 1,
            status: 'pending',
            amountMinor: 19_800,
            currency: 'RUB',
            holdExpiresAt: '2026-11-30T12:15:00+03:00',
            createdAt: '2026-11-30T12:00:00+03:00',
            capturedAt: null,
            accountedAt: null,
            signedSuccessReceivedAt: null,
            reviewStatus: 'not_required',
            refundedAmountMinor: 0,
            pendingRefundAmountMinor: 0,
        },
        offer: {
            paymentId: '7b2f4f3e-0d5a-4c66-9f70-3a9f7d5e1b22',
            redirectUrl: 'http://localhost:8081/pay/gw-1',
        },
        ...overrides,
    }
}

describe('Контракт чтения состояния оплаты заявки в SDK', () => {
    it.each([
        { label: 'действующее предложение', value: statusResponse() },
        {
            label: 'бесплатная подтверждённая заявка',
            value: statusResponse({
                amountMinor: 0,
                currency: null,
                holdExpiresAt: null,
                seats: [
                    {
                        ...statusResponse().seats[0],
                        status: 'confirmed',
                        effectiveStatus: 'confirmed',
                        amountMinor: 0,
                        currency: null,
                    },
                ],
                payment: null,
                offer: null,
            }),
        },
        {
            label: 'фактически истёкшая бронь без запуска воркера',
            value: statusResponse({
                amountMinor: 0,
                seats: [{ ...statusResponse().seats[0], effectiveStatus: 'expired' }],
                payment: null,
                offer: null,
            }),
        },
        {
            label: 'попыток ещё нет',
            value: statusResponse({ payment: null, offer: null }),
        },
        {
            label: 'результат шлюза неизвестен',
            value: statusResponse({
                payment: { ...statusResponse().payment, status: 'uncertain' },
                offer: null,
            }),
        },
        {
            label: 'успех ждёт применения, места не подтверждены',
            value: statusResponse({
                payment: {
                    ...statusResponse().payment,
                    status: 'succeeded',
                    capturedAt: '2026-11-30T12:05:00.123456+00:00',
                    signedSuccessReceivedAt: '2026-11-30T12:05:01+00:00',
                },
                offer: null,
            }),
        },
        {
            label: 'подтверждённый и назначенный возврат',
            value: statusResponse({
                payment: {
                    ...statusResponse().payment,
                    status: 'succeeded',
                    reviewStatus: 'refund_pending',
                    refundedAmountMinor: 9900,
                    pendingRefundAmountMinor: 9900,
                },
            }),
        },
        {
            label: 'точная строка суммы выше безопасного целого',
            value: statusResponse({
                amountMinor: '9223372036854775806',
                payment: {
                    ...statusResponse().payment,
                    amountMinor: '9007199254740993',
                },
            }),
        },
    ])('принимает ответ: $label', ({ value }) => {
        expect(groupPaymentStatusResponseSchema.safeParse(value).success).toBe(true)
    })

    it('отличает отсутствие попытки от известного результата', () => {
        expect(
            groupPaymentStatusResponseSchema.safeParse(
                statusResponse({ payment: null, offer: null }),
            ).success,
        ).toBe(true)
        expect(
            groupPaymentStatusResponseSchema.safeParse(
                statusResponse({ payment: { ...statusResponse().payment, status: 'created' } }),
            ).success,
        ).toBe(true)

        const { payment, ...withoutPayment } = statusResponse()
        expect(payment).toBeDefined()
        expect(groupPaymentStatusResponseSchema.safeParse(withoutPayment).success).toBe(false)
    })

    it('читает путь без сегмента локали и передаёт Bearer', async () => {
        let requestedUrl = ''
        let requestedMethod = ''
        const client = createClient({
            fetch: async (input, init) => {
                const request = input instanceof Request ? input : new Request(String(input), init)
                requestedUrl = request.url
                requestedMethod = request.method
                expect(request.headers.get('authorization')).toBe('Bearer token')

                return Response.json(statusResponse())
            },
        })

        const result = await getGroupPaymentStatus({
            client,
            path,
            headers: { Authorization: 'Bearer token' },
        })

        expect(requestedUrl).toContain(`/api/v1/registration-groups/${groupId}/payment-status`)
        expect(requestedUrl).not.toMatch(/\/api\/v1\/(ru|en)\//)
        expect(requestedMethod).toBe('GET')
        expect(result.data).toStrictEqual(statusResponse())
    })
})

import { createGroupPayment } from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, it } from 'vitest'

import { groupPaymentResponseSchema } from './codegen/schemas/groupPaymentResponseSchema'

const path = { groupId: '2c1f0f37-45f2-4b1d-8a38-2e1f6a6f0a11' }

function paymentResponse(overrides: Record<string, unknown> = {}) {
    return {
        groupId: path.groupId,
        paymentId: '7b2f4f3e-0d5a-4c66-9f70-3a9f7d5e1b22',
        paymentVersion: 1,
        currentPaymentVersion: 1,
        attemptNumber: 1,
        status: 'pending',
        amountMinor: 9900,
        currency: 'RUB',
        holdExpiresAt: '2026-11-30T12:15:00+03:00',
        redirectUrl: 'http://localhost:8081/pay/gw-1',
        createdAt: '2026-11-30T12:00:00+03:00',
        ...overrides,
    }
}

describe('Контракт создания оплаты заявки в SDK', () => {
    it.each([
        { label: 'ожидаемое предложение', value: paymentResponse() },
        {
            label: 'неизвестный результат без ссылки',
            value: paymentResponse({ status: 'uncertain', redirectUrl: null }),
        },
        {
            label: 'точная строка суммы выше безопасного целого',
            value: paymentResponse({ amountMinor: '9007199254740993' }),
        },
    ])('принимает ответ: $label', ({ value }) => {
        expect(groupPaymentResponseSchema.safeParse(value).success).toBe(true)
    })

    it('передаёт paymentVersion, путь и Idempotency-Key и сохраняет ошибку версии', async () => {
        const error = {
            code: 'payment_version_conflict',
            message: 'Состав заявки изменился.',
            requestId: 'request-one',
            details: { requestedVersion: 1, currentVersion: 2 },
        }
        const client = createClient({
            fetch: async (url, init) => {
                expect(url).toContain(`/api/v1/registration-groups/${path.groupId}/payments`)
                expect(new Headers(init?.headers).get('idempotency-key')).toBe('retry-key')
                await expect(new Response(init?.body).json()).resolves.toStrictEqual({
                    paymentVersion: 1,
                })
                return Response.json({ error }, { status: 409 })
            },
        })

        const result = await createGroupPayment({
            client,
            path,
            body: { paymentVersion: 1 },
            headers: { Authorization: 'Bearer token', 'Idempotency-Key': 'retry-key' },
        })

        expect(result.error).toStrictEqual({ error })
        expect(result.response?.status).toBe(409)
    })
})

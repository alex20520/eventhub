import type { CancellationFinancial } from './codegen/types/CancellationFinancial'

import { describe, expect, it } from 'vitest'

import { cancellationFinancialSchema } from './codegen/schemas/cancellationFinancialSchema'
import { myRegistrationGroupSeatSchema } from './codegen/schemas/myRegistrationGroupSeatSchema'

const payment = {
    paymentId: '00000000-0000-4000-8000-000000000001',
    status: 'uncertain',
    amountMinor: '9007199254740992',
    currency: 'RUB',
    capturedAt: null,
    accountedAt: null,
    signedSuccessReceivedAt: null,
    reviewStatus: 'not_required',
} as const

describe('Финансовое состояние отмены в generated SDK', () => {
    it('различает отсутствие операции и неизвестный исход существующей попытки', () => {
        const absent: CancellationFinancial = {
            status: 'not_required',
            reason: 'unpaid',
            payments: [],
            refunds: [],
        }
        const unknown: CancellationFinancial = {
            status: 'awaiting_reconciliation',
            reason: null,
            payments: [payment],
            refunds: [],
        }
        expect(cancellationFinancialSchema.parse(absent).payments).toStrictEqual([])
        expect(cancellationFinancialSchema.parse(unknown).payments[0]).toStrictEqual(payment)
        expect(cancellationFinancialSchema.safeParse({ ...unknown, payments: null }).success).toBe(
            false,
        )
    })

    it.each([
        'not_required',
        'awaiting_reconciliation',
        'no_refund',
        'refund_pending',
        'refunded',
        'refund_failed',
    ] as const)('принимает текущее состояние %s отдельно от статуса места', (status) => {
        expect(
            cancellationFinancialSchema.safeParse({
                status,
                reason: null,
                payments: [],
                refunds: [],
            }).success,
        ).toBe(true)
    })

    it('сохраняет точную долю, микросекунды и неизвестный результат возврата', () => {
        const state: CancellationFinancial = {
            status: 'refund_pending',
            reason: null,
            payments: [
                { ...payment, status: 'succeeded', capturedAt: '2030-01-01T10:00:00.250000+00:00' },
            ],
            refunds: [
                {
                    refundId: '00000000-0000-4000-8000-000000000002',
                    paymentId: payment.paymentId,
                    status: 'uncertain',
                    reason: 'cancelled_share',
                    amountMinor: payment.amountMinor,
                    currency: 'RUB',
                },
            ],
        }
        expect(cancellationFinancialSchema.parse(state)).toStrictEqual(state)
    })

    it('отсутствие отмены передаётся явными null в чтениях', () => {
        const seat = {
            registrationId: payment.paymentId,
            participant: { name: 'Участник', email: 'member@example.org' },
            status: 'confirmed',
            holdExpiresAt: null,
            amountMinor: 100,
            currency: 'RUB',
            cancellation: null,
            financial: null,
            payment: null,
            refund: null,
            actions: {
                pay: null,
                cancel: {
                    allowed: true,
                    reason: null,
                    cutoffAt: '2030-01-01T11:45:00.000000+00:00',
                    financialConsequence: {
                        status: 'not_required',
                        reason: 'unpaid',
                        amountMinor: 0,
                        currency: 'RUB',
                    },
                },
            },
        }
        expect(myRegistrationGroupSeatSchema.parse(seat)).toStrictEqual(seat)
        const { financial: _financial, ...incomplete } = seat
        expect(myRegistrationGroupSeatSchema.safeParse(incomplete).success).toBe(false)
    })

    it('читает активное место с неизвестной оплатой и возвратом независимо от отмены', () => {
        const seat = {
            registrationId: payment.paymentId,
            participant: { name: 'Участник', email: 'member@example.org' },
            status: 'expired',
            holdExpiresAt: '2030-01-01T10:00:00+00:00',
            amountMinor: payment.amountMinor,
            currency: 'RUB',
            cancellation: null,
            financial: null,
            payment: [{ ...payment, reviewStatus: 'open' }],
            refund: [
                {
                    refundId: '00000000-0000-4000-8000-000000000002',
                    paymentId: payment.paymentId,
                    status: 'uncertain',
                    reason: 'excess_payment',
                    amountMinor: payment.amountMinor,
                    currency: 'RUB',
                },
            ],
            actions: {
                pay: null,
                cancel: {
                    allowed: false,
                    reason: 'expired',
                    cutoffAt: '2030-01-01T11:45:00.000000+00:00',
                    financialConsequence: null,
                },
            },
        }
        expect(myRegistrationGroupSeatSchema.parse(seat)).toStrictEqual(seat)
        expect(myRegistrationGroupSeatSchema.safeParse({ ...seat, payment: [] }).success).toBe(
            false,
        )
        expect(myRegistrationGroupSeatSchema.safeParse({ ...seat, refund: [] }).success).toBe(false)
        const { payment: _payment, ...withoutPayment } = seat
        expect(myRegistrationGroupSeatSchema.safeParse(withoutPayment).success).toBe(false)
    })
})

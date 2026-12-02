import { en, Faker } from '@faker-js/faker'
import { describe, expect, it } from 'vitest'

import { fakeRegistrationPayAction } from './codegen/faker/createRegistrationPayAction'
import { cancellationConsequenceSchema } from './codegen/schemas/cancellationConsequenceSchema'
import { registrationCancelActionSchema } from './codegen/schemas/registrationCancelActionSchema'
import { registrationPayActionSchema } from './codegen/schemas/registrationPayActionSchema'

describe('Прогноз отмены в generated SDK', () => {
    it('генерирует суммы продолжения оплаты в пределах схемы SDK', () => {
        const faker = new Faker({ locale: en, seed: 65 })

        for (let i = 0; i < 128; i++) {
            registrationPayActionSchema.parse(fakeRegistrationPayAction({ faker }))
        }
    })

    it('сохраняет исходную группу, точную сумму и причины запрета продолжения оплаты', () => {
        const action = {
            allowed: true,
            reason: null,
            groupId: '00000000-0000-4000-8000-000000000001',
            paymentVersion: 2,
            amountMinor: '9007199254740993',
            currency: 'RUB',
            holdExpiresAt: '2030-01-16T11:45:00+00:00',
            paymentStatusUrl:
                '/api/v1/registration-groups/00000000-0000-4000-8000-000000000001/payment-status',
        }
        expect(registrationPayActionSchema.parse(action)).toStrictEqual(action)

        for (const reason of [
            'free',
            'hold_expired',
            'no_pending_seats',
            'payment_already_accounted',
            'awaiting_reconciliation',
        ]) {
            const denied = { ...action, allowed: false, reason }
            expect(registrationPayActionSchema.parse(denied)).toStrictEqual(denied)
        }

        for (const amountMinor of [Number.MAX_SAFE_INTEGER + 1, -1, '1.5']) {
            expect(registrationPayActionSchema.safeParse({ ...action, amountMinor }).success).toBe(
                false,
            )
        }
    })

    it.each(['not_required', 'full_refund', 'no_refund', 'awaiting_reconciliation'])(
        'принимает состояние %s и точную сумму отдельно от сохранённой отмены',
        (status) => {
            const consequence = {
                status,
                reason: null,
                amountMinor: status === 'awaiting_reconciliation' ? null : '9007199254740993',
                currency: 'RUB',
            }
            const action = {
                allowed: true,
                reason: null,
                cutoffAt: '2030-01-16T11:45:00.250000+00:00',
                financialConsequence: consequence,
            }
            expect(registrationCancelActionSchema.parse(action)).toStrictEqual(action)
        },
    )

    it('сохраняет причину запрета и явное отсутствие прогноза', () => {
        const blocked = {
            allowed: false,
            reason: 'cancellation_closed',
            cutoffAt: '2030-01-16T11:45:00.000000+00:00',
            financialConsequence: null,
        }
        expect(registrationCancelActionSchema.parse(blocked)).toStrictEqual(blocked)
        const { cutoffAt: _cutoffAt, ...withoutCutoff } = blocked
        expect(registrationCancelActionSchema.safeParse(withoutCutoff).success).toBe(false)
        const { financialConsequence: _consequence, ...withoutConsequence } = blocked
        expect(registrationCancelActionSchema.safeParse(withoutConsequence).success).toBe(false)
        expect(
            registrationCancelActionSchema.safeParse({ ...blocked, reason: 'unknown' }).success,
        ).toBe(false)
    })

    it.each([Number.MAX_SAFE_INTEGER + 1, -1, '-1', '1.5', 'abc'])(
        'отклоняет неточную или нецелую сумму %s',
        (amountMinor) => {
            expect(
                cancellationConsequenceSchema.safeParse({
                    status: 'full_refund',
                    reason: null,
                    amountMinor,
                    currency: 'RUB',
                }).success,
            ).toBe(false)
        },
    )
})

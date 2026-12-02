import { describe, expect, it } from 'vitest'

import { cancellationConsequenceSchema } from './codegen/schemas/cancellationConsequenceSchema'
import { registrationCancelActionSchema } from './codegen/schemas/registrationCancelActionSchema'

describe('Прогноз отмены в generated SDK', () => {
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
            expect(registrationCancelActionSchema.parse(action)).toEqual(action)
        },
    )

    it('сохраняет причину запрета и явное отсутствие прогноза', () => {
        const blocked = {
            allowed: false,
            reason: 'cancellation_closed',
            cutoffAt: '2030-01-16T11:45:00.000000+00:00',
            financialConsequence: null,
        }
        expect(registrationCancelActionSchema.parse(blocked)).toEqual(blocked)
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

import type { GroupPaymentResponse } from '@repo/api'

import type { PaymentOperation } from '#/modules/registration/payment-operation'
import type { CheckoutSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'

import { afterEach, describe, expect, it, vi } from 'vitest'

import {
    canStartCheckoutPayment,
    checkoutPaymentRedirect,
} from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout-payment'

const groupId = '019b1000-0000-7000-8000-000000000004'
const holdExpiresAt = '2030-01-01T12:15:00Z'
const redirectUrl = 'https://gateway.example.test/pay/current'
const operation: PaymentOperation = {
    version: 1,
    groupId,
    ownerUserId: '019b1000-0000-7000-8000-000000000001',
    key: '019b1000-0000-7000-8000-000000000007',
    paymentVersion: 3,
}
const attempt: GroupPaymentResponse = {
    groupId,
    paymentId: '019b1000-0000-7000-8000-000000000008',
    paymentVersion: 3,
    currentPaymentVersion: 3,
    attemptNumber: 2,
    status: 'pending',
    amountMinor: 10_000,
    currency: 'RUB',
    holdExpiresAt,
    redirectUrl,
    createdAt: '2030-01-01T12:00:00Z',
}

function current(overrides: Partial<CheckoutSnapshot> = {}): CheckoutSnapshot {
    return {
        groupId,
        eventId: 'checkout-event',
        paymentVersion: 3,
        amountMinor: 10_000,
        currency: 'RUB',
        holdExpiresAt,
        payAllowed: true,
        awaitingReconciliation: false,
        seats: [
            {
                registrationId: '019b1000-0000-7000-8000-000000000002',
                participant: { name: 'Оставшийся участник', email: 'remaining@example.test' },
                status: 'pending_payment',
                effectiveStatus: 'pending_payment',
                amountMinor: 10_000,
                currency: 'RUB',
            },
        ],
        payment: null,
        offer: { paymentId: attempt.paymentId, redirectUrl },
        ...overrides,
    }
}

afterEach(() => vi.useRealTimers())

describe('актуальное предложение оплаты после частичной отмены', () => {
    it('разрешает только предложение оставшегося места по исходному сроку', () => {
        vi.useFakeTimers()
        vi.setSystemTime(Date.parse(holdExpiresAt) - 1000)
        expect(canStartCheckoutPayment(current())).toBe(true)
        expect(checkoutPaymentRedirect(current(), attempt, operation)).toBe(redirectUrl)
        vi.setSystemTime(Date.parse(holdExpiresAt))
        expect(checkoutPaymentRedirect(current(), attempt, operation)).toBeNull()
    })

    it('во время сверки не позволяет начать оплату или вернуть прежнюю ссылку', () => {
        const snapshot = current({ offer: null, payAllowed: false, awaitingReconciliation: true })
        expect(canStartCheckoutPayment(snapshot)).toBe(false)
        expect(checkoutPaymentRedirect(snapshot, attempt, operation)).toBeNull()
    })

    it.each([
        { paymentVersion: 2, currentPaymentVersion: 2, amountMinor: 20_000 },
        { paymentVersion: 2, currentPaymentVersion: 3, amountMinor: 20_000 },
        { amountMinor: 20_000 },
        { currency: 'USD' },
        { groupId: '019b1000-0000-7000-8000-000000000009' },
        { holdExpiresAt: '2030-01-01T12:16:00Z' },
        { redirectUrl: 'https://gateway.example.test/pay/old' },
        { paymentId: '019b1000-0000-7000-8000-000000000009' },
    ])('не возвращает старую ссылку из несовместимого ответа %j', (overrides) => {
        expect(
            checkoutPaymentRedirect(current(), { ...attempt, ...overrides }, operation),
        ).toBeNull()
    })

    it('операция прежней версии не открывает даже совпавшую ссылку', () => {
        expect(
            checkoutPaymentRedirect(current(), attempt, { ...operation, paymentVersion: 2 }),
        ).toBeNull()
        expect(checkoutPaymentRedirect(null, attempt, operation)).toBeNull()
    })
})

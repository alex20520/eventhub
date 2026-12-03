import type { GroupPaymentStatusPayment, GroupPaymentStatusResponse } from '@repo/api'

import { describe, expect, it } from 'vitest'

import { isPaymentResultPending } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-polling'

function snapshot(
    payment: Partial<GroupPaymentStatusPayment> | null,
    effectiveStatus: 'cancelled' | 'confirmed' | 'expired' | 'pending_payment' = 'pending_payment',
): GroupPaymentStatusResponse {
    return {
        groupId: '019b1000-0000-7000-8000-000000000004',
        eventId: 'result-event',
        paymentVersion: 1,
        amountMinor: 100,
        currency: 'RUB',
        holdExpiresAt: '2020-01-01T10:00:00Z',
        offer: null,
        seats: [
            {
                registrationId: '019b1000-0000-7000-8000-000000000003',
                status: 'pending_payment',
                effectiveStatus,
                amountMinor: 100,
                currency: 'RUB',
            },
        ],
        payment:
            payment === null
                ? null
                : {
                      paymentId: '019b1000-0000-7000-8000-000000000005',
                      paymentVersion: 1,
                      attemptNumber: 1,
                      status: 'pending',
                      amountMinor: 100,
                      currency: 'RUB',
                      holdExpiresAt: '2020-01-01T10:00:00Z',
                      createdAt: '2020-01-01T09:00:00Z',
                      accountedAt: null,
                      capturedAt: null,
                      signedSuccessReceivedAt: null,
                      reviewStatus: 'not_required',
                      refundedAmountMinor: 0,
                      pendingRefundAmountMinor: 0,
                      ...payment,
                  },
    }
}

describe('Ожидание определяется только ответом сервера', () => {
    it.each(['created', 'uncertain', 'pending', 'succeeded'] as const)(
        'продолжает опрос неразрешённой попытки %s даже после серверного истечения мест',
        (status) => {
            expect(isPaymentResultPending(snapshot({ status }, 'expired'))).toBe(true)
        },
    )

    it('продолжает опрос принятого успеха, сверки и возврата, включая точную строковую сумму', () => {
        expect(
            isPaymentResultPending(
                snapshot({ status: 'failed', signedSuccessReceivedAt: '2020-01-01T10:00:00Z' }),
            ),
        ).toBe(true)
        expect(
            isPaymentResultPending(
                snapshot(
                    {
                        status: 'succeeded',
                        accountedAt: '2020-01-01T10:00:00Z',
                        reviewStatus: 'refund_pending',
                    },
                    'cancelled',
                ),
            ),
        ).toBe(true)
        expect(isPaymentResultPending(snapshot({ status: 'failed', reviewStatus: 'open' }))).toBe(
            true,
        )
        expect(
            isPaymentResultPending(
                snapshot(
                    {
                        status: 'succeeded',
                        accountedAt: '2020-01-01T10:00:00Z',
                        pendingRefundAmountMinor: '9007199254740993',
                    },
                    'confirmed',
                ),
            ),
        ).toBe(true)
    })

    it.each(['confirmed', 'expired', 'cancelled'] as const)(
        'завершает опрос места %s без попыток, независимо от сохранённого pending_payment',
        (status) => {
            expect(isPaymentResultPending(snapshot(null, status))).toBe(false)
        },
    )

    it('не принимает окончательный отказ попытки, учтённую оплату и завершённую сверку за ожидание', () => {
        expect(isPaymentResultPending(null)).toBe(false)
        expect(isPaymentResultPending(snapshot(null))).toBe(true)
        expect(isPaymentResultPending(snapshot({ status: 'failed' }))).toBe(false)
        expect(isPaymentResultPending(snapshot({ status: 'expired' }))).toBe(false)
        expect(
            isPaymentResultPending(
                snapshot({ status: 'succeeded', accountedAt: '2020-01-01T10:00:00Z' }, 'confirmed'),
            ),
        ).toBe(false)
        expect(
            isPaymentResultPending(
                snapshot({ status: 'succeeded', reviewStatus: 'resolved_refunded' }, 'expired'),
            ),
        ).toBe(false)
        expect(
            isPaymentResultPending(
                snapshot(
                    { status: 'uncertain', reviewStatus: 'resolved_by_decision' },
                    'cancelled',
                ),
            ),
        ).toBe(false)
    })
})

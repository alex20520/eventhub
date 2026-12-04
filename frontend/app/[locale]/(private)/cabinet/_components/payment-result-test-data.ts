import type { CancellationPayment, MyRegistrationGroupResponse } from '@repo/api'

export const groupId = '019b1000-0000-7000-8000-000000000004'
export const ownerUserId = '019b1000-0000-7000-8000-000000000001'
export const paymentId = '019b1000-0000-7000-8000-000000000009'

export function payment(overrides: Partial<CancellationPayment> = {}): CancellationPayment {
    return {
        paymentId,
        status: 'succeeded',
        amountMinor: '9007199254740993',
        currency: 'RUB',
        capturedAt: '2030-01-01T09:50:00Z',
        accountedAt: '2030-01-01T09:51:00Z',
        signedSuccessReceivedAt: '2030-01-01T09:51:00Z',
        reviewStatus: 'not_required',
        ...overrides,
    }
}

export function groupData(paid = false): MyRegistrationGroupResponse {
    return {
        group: {
            groupId,
            eventId: 'result-event',
            isGroupAuthor: true,
            registrationMode: 'group',
            event: {
                title: 'Result event',
                url: '/events/result-event',
                startsAt: '2030-01-01T10:00:00Z',
                endsAt: null,
                timezone: 'Europe/Moscow',
                published: true,
                lastReschedule: null,
            },
            amountMinor: paid ? '18014398509481987' : 0,
            currency: paid ? 'RUB' : null,
            holdExpiresAt: null,
            seats: ['Alpha', 'Beta'].map((name, index) => ({
                registrationId: `019b1000-0000-7000-8000-00000000000${index + 2}`,
                participant: { name, email: `${name.toLowerCase()}@example.test` },
                status: 'confirmed',
                amountMinor: paid ? '9007199254740993' : 0,
                currency: paid ? 'RUB' : null,
                holdExpiresAt: null,
                cancellation: null,
                financial: null,
                payment: paid ? [payment()] : null,
                refund: null,
                actions: {
                    cancel: {
                        allowed: false,
                        reason: 'cancellation_closed',
                        cutoffAt: '2030-01-01T09:45:00Z',
                        financialConsequence: null,
                    },
                    pay: null,
                },
            })),
        },
    }
}

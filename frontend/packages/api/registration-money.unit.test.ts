import { createRegistrationGroup } from '@repo/api'
import { createClient } from '@repo/api/client'
import { describe, expect, it } from 'vitest'

import { registrationResponseSchema } from './codegen/schemas/registrationResponseSchema'

const body = {
    eventId: 'event-one',
    participants: [{ name: 'Иван Петров', email: 'ivan@example.test' }],
}

function registrationResponse(amountMinor: number | string, seatAmountMinor: number | string) {
    return {
        groupId: 'group-one',
        eventId: 'event-one',
        seats: [
            {
                registrationId: 'registration-one',
                participantName: 'Иван Петров',
                status: 'pending_payment',
                amountMinor: seatAmountMinor,
                currency: 'RUB',
            },
        ],
        amountMinor,
        holdExpiresAt: '2026-11-25T12:00:00+03:00',
        currency: 'RUB',
    }
}

const invalidAmounts = [
    {
        label: 'небезопасное число выше Number.MAX_SAFE_INTEGER',
        value: Number.MAX_SAFE_INTEGER + 1,
    },
    { label: 'отрицательную строку', value: '-1' },
    { label: 'дробную строку', value: '1.5' },
    { label: 'нечисловую строку', value: 'abc' },
]

describe('денежные суммы заявки на регистрацию', () => {
    it.each([
        {
            label: 'сохраняет небольшие числовые суммы при создании 201',
            status: 201,
            amountMinor: 9900,
        },
        {
            label: 'сохраняет Number.MAX_SAFE_INTEGER при создании 201',
            status: 201,
            amountMinor: Number.MAX_SAFE_INTEGER,
        },
        {
            label: 'сохраняет точную строку int64 выше JS-safe диапазона при повторе 200',
            status: 200,
            amountMinor: '9007199254740992',
        },
        {
            label: 'сохраняет максимальную строку int64 при создании 201',
            status: 201,
            amountMinor: '9223372036854775807',
        },
        {
            label: 'сохраняет числовую сумму места и строковую общую сумму при повторе 200',
            status: 200,
            amountMinor: '9007199254740992',
            seatAmountMinor: 4_503_599_627_370_496,
        },
    ])('$label', async ({ amountMinor, seatAmountMinor, status }) => {
        const expectedSeatAmount = seatAmountMinor ?? amountMinor
        const response = registrationResponse(amountMinor, expectedSeatAmount)
        const client = createClient({
            fetch: async () =>
                Response.json(response, {
                    status,
                    headers: { 'Content-Type': 'application/json' },
                }),
        })
        const result = await createRegistrationGroup({ client, body })

        expect(result.error).toBeUndefined()
        expect(result.response?.status).toBe(status)
        expect(result.data?.amountMinor).toBe(amountMinor)
        expect(result.data?.seats[0]?.amountMinor).toBe(expectedSeatAmount)
    })

    it.each(invalidAmounts)('отклоняет $label в общей сумме', ({ value }) => {
        const result = registrationResponseSchema.safeParse(registrationResponse(value, 9900))

        expect(result.success).toBe(false)
    })

    it.each(invalidAmounts)('отклоняет $label в сумме места', ({ value }) => {
        const result = registrationResponseSchema.safeParse(registrationResponse(9900, value))

        expect(result.success).toBe(false)
    })
})

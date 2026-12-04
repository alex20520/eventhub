import type { MyActiveEventRegistrationResponse } from '@repo/api'

import { zMyActiveEventRegistrationResponse } from '@repo/api/schemas'
import { describe, expect, expectTypeOf, it } from 'vitest'

const seat = {
    registrationId: '019b1000-0000-7000-8000-000000000003',
    groupId: '019b1000-0000-7000-8000-000000000004',
    status: 'confirmed',
    holdExpiresAt: null,
}

describe('Контракт собственного действующего места события', () => {
    it('различает отсутствие места и ошибочный ответ', () => {
        expect(zMyActiveEventRegistrationResponse.parse({ registration: null })).toStrictEqual({
            registration: null,
        })
        expect(zMyActiveEventRegistrationResponse.parse({ registration: seat })).toStrictEqual({
            registration: seat,
        })
        expect(zMyActiveEventRegistrationResponse.safeParse({}).success).toBe(false)
        expectTypeOf<MyActiveEventRegistrationResponse['registration']>().toBeNullable()
    })

    it.each(['cancelled', 'expired', 'unknown'])('отклоняет недействующий статус %s', (status) => {
        expect(
            zMyActiveEventRegistrationResponse.safeParse({ registration: { ...seat, status } })
                .success,
        ).toBe(false)
    })

    it('принимает бронь со сроком и отклоняет персональные поля внутри места', () => {
        const pending = {
            ...seat,
            status: 'pending_payment',
            holdExpiresAt: '2099-12-10T12:00:00Z',
        }
        expect(zMyActiveEventRegistrationResponse.parse({ registration: pending })).toStrictEqual({
            registration: pending,
        })
        expect(
            zMyActiveEventRegistrationResponse.safeParse({
                registration: { ...seat, email: 'private@example.test' },
            }).success,
        ).toBe(false)
    })

    it('отклоняет бронь без срока', () => {
        expect(
            zMyActiveEventRegistrationResponse.safeParse({
                registration: { ...seat, status: 'pending_payment' },
            }).success,
        ).toBe(false)

        type Seat = NonNullable<MyActiveEventRegistrationResponse['registration']>

        expectTypeOf<
            Extract<Seat, { status: 'pending_payment' }>['holdExpiresAt']
        >().toEqualTypeOf<string>()
    })
})

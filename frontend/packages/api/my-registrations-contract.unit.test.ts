import type { MyRegistrationEvent } from './codegen/types/MyRegistrationEvent'
import type { MyRegistrationGroup } from './codegen/types/MyRegistrationGroup'
import type { MyRegistrationItem } from './codegen/types/MyRegistrationItem'
import type { MyRegistrationReschedule } from './codegen/types/MyRegistrationReschedule'

import { describe, expect, expectTypeOf, it } from 'vitest'

import { fakeMyRegistrationEvent } from './codegen/faker/createMyRegistrationEvent'
import { fakeMyRegistrationGroup } from './codegen/faker/createMyRegistrationGroup'
import { fakeMyRegistrationGroupSeat } from './codegen/faker/createMyRegistrationGroupSeat'
import { fakeMyRegistrationItem } from './codegen/faker/createMyRegistrationItem'
import { fakeMyRegistrationReschedule } from './codegen/faker/createMyRegistrationReschedule'
import { myRegistrationEventSchema } from './codegen/schemas/myRegistrationEventSchema'
import { myRegistrationGroupSchema } from './codegen/schemas/myRegistrationGroupSchema'
import { myRegistrationItemSchema } from './codegen/schemas/myRegistrationItemSchema'

/** Проверяет, что сгенерированная схема требует именно булев признак авторства. */
function expectRequiredBooleanAuthorship(
    schema: { safeParse: (value: unknown) => { success: boolean } },
    value: unknown,
): void {
    expect(schema.safeParse(value).success).toBe(true)

    const { isGroupAuthor, ...withoutAuthor } = value as Record<string, unknown>
    expect(isGroupAuthor).toBeTypeOf('boolean')
    expect(schema.safeParse(withoutAuthor).success).toBe(false)
    expect(schema.safeParse({ ...withoutAuthor, isGroupAuthor: 'true' }).success).toBe(false)
    expect(schema.safeParse({ ...withoutAuthor, isGroupAuthor: true }).success).toBe(true)
    expect(schema.safeParse({ ...withoutAuthor, isGroupAuthor: false }).success).toBe(true)
}

describe('Контракт авторства группы в SDK', () => {
    it('требует isGroupAuthor в элементе списка и деталей места', () => {
        expectRequiredBooleanAuthorship(
            myRegistrationItemSchema,
            fakeMyRegistrationItem(
                {},
                {
                    amountMinor: 100,
                    cancellation: null,
                    financial: null,
                    payment: null,
                    refund: null,
                },
            ),
        )
    })

    it('требует isGroupAuthor в деталях группы', () => {
        expectRequiredBooleanAuthorship(
            myRegistrationGroupSchema,
            fakeMyRegistrationGroup(
                {},
                {
                    amountMinor: 100,
                    seats: [
                        fakeMyRegistrationGroupSeat(
                            {},
                            {
                                amountMinor: 100,
                                cancellation: null,
                                financial: null,
                                payment: null,
                                refund: null,
                            },
                        ),
                    ],
                },
            ),
        )
    })

    it('публикует isGroupAuthor в сгенерированных типах как обязательный boolean', () => {
        expectTypeOf<MyRegistrationItem['isGroupAuthor']>().toEqualTypeOf<boolean>()
        expectTypeOf<MyRegistrationGroup['isGroupAuthor']>().toEqualTypeOf<boolean>()
    })
})

describe('Контракт последнего переноса в SDK', () => {
    it('требует nullable объект lastReschedule и его обязательные поля', () => {
        const event = fakeMyRegistrationEvent()
        expect(myRegistrationEventSchema.safeParse(event).success).toBe(true)

        const { lastReschedule, ...withoutReschedule } = event
        expect(lastReschedule === null || typeof lastReschedule === 'object').toBe(true)
        expect(myRegistrationEventSchema.safeParse(withoutReschedule).success).toBe(false)
        expect(
            myRegistrationEventSchema.safeParse({ ...withoutReschedule, lastReschedule: null })
                .success,
        ).toBe(true)

        const reschedule = fakeMyRegistrationReschedule()
        expect(
            myRegistrationEventSchema.safeParse({
                ...withoutReschedule,
                lastReschedule: reschedule,
            }).success,
        ).toBe(true)

        const { newTimezone, ...withoutTimezone } = reschedule
        expect(newTimezone).toBeTypeOf('string')
        expect(
            myRegistrationEventSchema.safeParse({
                ...withoutReschedule,
                lastReschedule: withoutTimezone,
            }).success,
        ).toBe(false)
    })

    it('публикует lastReschedule как обязательное nullable-поле типа', () => {
        expectTypeOf<
            MyRegistrationEvent['lastReschedule']
        >().toEqualTypeOf<MyRegistrationReschedule | null>()
    })
})

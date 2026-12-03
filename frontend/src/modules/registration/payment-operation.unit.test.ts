import type { PaymentOperation } from '#/modules/registration/payment-operation'

import { beforeEach, expect, it, vi } from 'vitest'

import {
    clearParticipantOperationContext,
    paymentOperationContextKey,
    reconcileParticipantOperationOwner,
} from '#/modules/participant-session/operation-context'
import {
    clearPaymentOperation,
    readPaymentOperation,
    savePaymentOperation,
} from '#/modules/registration/payment-operation'

const operation: PaymentOperation = {
    version: 1,
    ownerUserId: '019b1000-0000-7000-8000-000000000001',
    groupId: '019b1000-0000-7000-8000-000000000004',
    key: '019b1000-0000-4000-8000-000000000008',
    paymentVersion: 3,
}
const data = new Map<string, string>()
const storage = {
    getItem: (key: string) => data.get(key) ?? null,
    setItem: (key: string, value: string) => {
        data.set(key, value)
    },
    removeItem: (key: string) => {
        data.delete(key)
    },
}

beforeEach(() => {
    data.clear()
    vi.stubGlobal('sessionStorage', storage)
})

it('restores only the exact pending key and version for the same owner and group', () => {
    expect(savePaymentOperation(operation)).toBe(true)
    expect(readPaymentOperation(operation.ownerUserId, operation.groupId)).toStrictEqual(operation)
    expect(
        readPaymentOperation(operation.ownerUserId, '019b1000-0000-7000-8000-000000000005'),
    ).toBeNull()
    const second = { ...operation, groupId: '019b1000-0000-7000-8000-000000000005' }
    data.set(paymentOperationContextKey, JSON.stringify(operation))
    expect(savePaymentOperation(second)).toBe(true)
    expect(readPaymentOperation(operation.ownerUserId, operation.groupId)).toStrictEqual(operation)
    clearPaymentOperation(second.ownerUserId, second.groupId)
    expect(readPaymentOperation(operation.ownerUserId, operation.groupId)).toStrictEqual(operation)
    expect(readPaymentOperation(second.ownerUserId, second.groupId)).toBeNull()
})

it.each([
    { ...operation, paymentVersion: 0 },
    { ...operation, paymentVersion: '3' },
    { ...operation, key: 'arbitrary' },
    { ...operation, groupId: '//foreign' },
    { ...operation, token: 'untrusted' },
    { ...operation, version: 2 },
])('discards untrusted operation data: %j', (value) => {
    data.set(paymentOperationContextKey, JSON.stringify(value))
    expect(readPaymentOperation(operation.ownerUserId, operation.groupId)).toBeNull()
    expect(data.has(paymentOperationContextKey)).toBe(false)
})

it('clears payment context on owner change and sign out', () => {
    savePaymentOperation(operation)
    reconcileParticipantOperationOwner('019b1000-0000-7000-8000-000000000002')
    expect(data.has(paymentOperationContextKey)).toBe(false)
    savePaymentOperation(operation)
    clearParticipantOperationContext()
    expect(data.has(paymentOperationContextKey)).toBe(false)
})

it('reports storage failure before any POST can be started', () => {
    vi.spyOn(storage, 'setItem').mockImplementation(() => {
        throw new Error('unavailable')
    })
    expect(savePaymentOperation(operation)).toBe(false)
})

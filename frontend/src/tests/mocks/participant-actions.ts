import type { RegistrationCreateRequest } from '@repo/api'
import type { Mock } from 'vitest'

import { zGroupPaymentResponse, zRegistrationResponse } from '@repo/api/schemas'
import { vi } from 'vitest'

import { actionResult } from '#/server/action-result'

export const signOutAction: Mock = vi.fn()
export const requestEmailCodeAction: Mock = vi.fn()
export const verifyEmailCodeAction: Mock = vi.fn()

async function post(path: string, body: unknown, key: string, owner: string) {
    return fetch(path, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            'Content-Type': 'application/json',
            'Idempotency-Key': key,
            'x-participant-owner-id': owner,
        },
        body: JSON.stringify(body),
    })
}

export async function createRegistrationAction(
    body: RegistrationCreateRequest,
    key: string,
    owner: string,
) {
    return actionResult(
        await post('/api/participant/registrations', body, key, owner),
        zRegistrationResponse,
    )
}

export async function createPaymentAction(
    groupId: string,
    paymentVersion: number,
    key: string,
    owner: string,
) {
    const response = await post(
        `/api/participant/registration-groups/${groupId}/payments`,
        { paymentVersion },
        key,
        owner,
    )
    return actionResult(response, zGroupPaymentResponse)
}

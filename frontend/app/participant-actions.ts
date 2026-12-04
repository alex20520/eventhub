'use server'

import type { RegistrationCreateRequest } from '@repo/api'

import type { EmailCodeRequestResult } from '#/modules/participant-session/action-result'

import { zGroupPaymentResponse, zRegistrationResponse } from '@repo/api/schemas'
import { cookies } from 'next/headers'

import { actionResult, invalidActionOrigin } from '#/server/action-result'
import { groupPaymentCommand } from '#/server/checkout-payment-handler'
import { hasActionOrigin } from '#/server/participant-http'
import {
    createRegistrationCommand,
    createSessionCommand,
    emailCodeCommand,
    revokeSessionCommand,
} from '#/server/participant-session-handlers'

export async function createRegistrationAction(
    body: RegistrationCreateRequest,
    key: string,
    owner: string,
) {
    if (!(await hasActionOrigin())) {
        return invalidActionOrigin
    }
    return actionResult(
        await createRegistrationCommand(body, key, owner, await cookies()),
        zRegistrationResponse,
    )
}

export async function createPaymentAction(
    groupId: string,
    paymentVersion: number,
    key: string,
    owner: string,
) {
    if (!(await hasActionOrigin())) {
        return invalidActionOrigin
    }
    return actionResult(
        await groupPaymentCommand(groupId, { paymentVersion }, key, owner),
        zGroupPaymentResponse,
    )
}

export async function requestEmailCodeAction(email: string): Promise<EmailCodeRequestResult> {
    if (!(await hasActionOrigin())) {
        return { status: 'forbidden' }
    }

    const response = await emailCodeCommand({ email })

    switch (response.status) {
        case 202: {
            return { status: 'accepted' }
        }
        case 422: {
            return { status: 'invalid-email' }
        }
        case 429: {
            return { status: 'rate-limited', retryAfter: response.headers.get('Retry-After') }
        }
        default: {
            return { status: 'unavailable' }
        }
    }
}

export async function verifyEmailCodeAction(
    email: string,
    code: string,
): Promise<'accepted' | 'invalid' | 'unavailable'> {
    if (!(await hasActionOrigin())) {
        return 'unavailable'
    }

    const response = await createSessionCommand({ email, code })

    if (response.status === 401 || response.status === 422) {
        return 'invalid'
    }

    if (response.status !== 201) {
        return 'unavailable'
    }

    const store = await cookies()

    for (const cookie of response.cookies.getAll()) {
        store.set(cookie)
    }
    return 'accepted'
}

export async function signOutAction() {
    if (!(await hasActionOrigin())) {
        return { confirmed: false }
    }

    const store = await cookies()
    const response = await revokeSessionCommand(store)

    for (const cookie of response.cookies.getAll()) {
        store.set(cookie)
    }
    return { confirmed: response.status === 204 }
}

import type {
    CreateRegistrationGroupBody,
    CreateSessionBody,
    RequestEmailCodeBody,
} from '@repo/api'

import { isIP } from 'node:net'

import {
    createRegistrationGroup,
    createSession,
    getSession,
    requestEmailCode,
    revokeSession,
} from '@repo/api'
import { createClient } from '@repo/api/client'
import { cookies, headers } from 'next/headers'

import { serverEnvironment } from '#/env/server'

import 'server-only'

export const participantSessionCookie = 'eventhub-participant-session'

export interface SessionCookies {
    get: (name: string) => { value: string } | undefined
}

export function readParticipantSessionToken(store: SessionCookies): string | null {
    const token = store.get(participantSessionCookie)?.value
    return token !== undefined && token !== '' ? token : null
}

export async function participantClient(token?: string) {
    // Proxy допускает только аутентифицированный ingress и удаляет его секрет.
    const requestHeaders = await headers()
    const address = requestHeaders.get('x-eventhub-client-ip') ?? ''

    if (isIP(address) === 0) {
        throw new Error('Verified participant source is unavailable')
    }

    return createClient({
        baseUrl: serverEnvironment.BACK_INTERNAL_URL,
        fetch: async (input, init) => globalThis.fetch(input, init),
        credentials: 'omit',
        cache: 'no-store',
        redirect: 'error',
        headers: {
            'X-Forwarded-For': address,
            ...(token !== undefined && token !== '' ? { Authorization: `Bearer ${token}` } : {}),
        },
    })
}

export async function requestParticipantEmailCode(body: RequestEmailCodeBody) {
    return requestEmailCode({ client: await participantClient(), body })
}

/** The credential result must only be consumed by the login Route Handler. */
export async function createParticipantSession(body: CreateSessionBody) {
    return createSession({ client: await participantClient(), body })
}

/** Server Components may omit the store; Route Handlers pass request.cookies. */
export async function getParticipantSession(store?: SessionCookies) {
    const token = readParticipantSessionToken(store ?? (await cookies()))
    return token === null ? null : getParticipantSessionWithToken(token)
}

export async function getParticipantSessionWithToken(token: string) {
    return getSession({ client: await participantClient(token) })
}

export async function revokeParticipantSession(store?: SessionCookies) {
    const token = readParticipantSessionToken(store ?? (await cookies()))
    return token === null ? null : revokeSession({ client: await participantClient(token) })
}

/** Reuse the credential already captured and authenticated by the Route Handler. */
export async function createParticipantRegistration(
    body: CreateRegistrationGroupBody,
    idempotencyKey: string,
    token: string,
) {
    return createRegistrationGroup({
        client: await participantClient(token),
        body,
        headers: { 'Idempotency-Key': idempotencyKey },
    })
}

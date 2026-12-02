import type {
    CreateRegistrationGroupBody,
    CreateSessionBody,
    RequestEmailCodeBody,
} from '@repo/api'

import {
    createRegistrationGroup,
    createSession,
    getSession,
    requestEmailCode,
    revokeSession,
} from '@repo/api'
import { createClient } from '@repo/api/client'
import { cookies } from 'next/headers'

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

export function participantClient(token?: string) {
    // Bypass the starter's browser/mock transport. Credentials stay on this server,
    // and neither incoming Cookie/Authorization nor forwarded headers are copied.
    // Without real ingress, the API sees the single adapter connection source.
    // Independent visitor-source limits require authenticated ingress source
    // propagation and matching API proxy trust configuration (docs/bff-proxy.md).
    return createClient({
        baseUrl: serverEnvironment.BACK_INTERNAL_URL,
        fetch: async (input, init) => globalThis.fetch(input, init),
        credentials: 'omit',
        cache: 'no-store',
        redirect: 'error',
        headers: token !== undefined && token !== '' ? { Authorization: `Bearer ${token}` } : {},
    })
}

export async function requestParticipantEmailCode(body: RequestEmailCodeBody) {
    return requestEmailCode({ client: participantClient(), body })
}

/** The credential result must only be consumed by the login Route Handler. */
export async function createParticipantSession(body: CreateSessionBody) {
    return createSession({ client: participantClient(), body })
}

/** Server Components may omit the store; Route Handlers pass request.cookies. */
export async function getParticipantSession(store?: SessionCookies) {
    const token = readParticipantSessionToken(store ?? (await cookies()))
    return token === null ? null : getParticipantSessionWithToken(token)
}

export async function getParticipantSessionWithToken(token: string) {
    return getSession({ client: participantClient(token) })
}

export async function revokeParticipantSession(store?: SessionCookies) {
    const token = readParticipantSessionToken(store ?? (await cookies()))
    return token === null ? null : revokeSession({ client: participantClient(token) })
}

/** Reuse the credential already captured and authenticated by the Route Handler. */
export async function createParticipantRegistration(
    body: CreateRegistrationGroupBody,
    idempotencyKey: string,
    token: string,
) {
    return createRegistrationGroup({
        client: participantClient(token),
        body,
        headers: { 'Idempotency-Key': idempotencyKey },
    })
}

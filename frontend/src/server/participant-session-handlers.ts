import type { NextRequest } from 'next/server'

import type { SessionCookies } from '#/server/participant-session'

import {
    zCreateRegistrationGroupBody,
    zCreateRegistrationGroupHeaderIdempotencyKey,
    zCreateSessionBody,
    zErrorResponse,
    zRegistrationParticipantRequest,
    zRequestEmailCodeBody,
} from '@repo/api/schemas'
import { NextResponse } from 'next/server'
import { z } from 'zod'

import {
    clearSession,
    cookieOptions,
    errorResponse,
    isSameOrigin,
    participantOwnerPreconditionHeader,
    privateHeaders,
} from '#/server/participant-http'
import {
    createParticipantRegistration,
    createParticipantSession,
    getParticipantSession,
    getParticipantSessionWithToken,
    participantSessionCookie,
    readParticipantSessionToken,
    requestParticipantEmailCode,
    revokeParticipantSession,
} from '#/server/participant-session'

import 'server-only'

function emptyResponse(status: number) {
    return new NextResponse(null, { status, headers: privateHeaders })
}

const registrationErrorDetailsSchema = zErrorResponse.shape.error.shape.details
    .pick({
        available: true,
        emails: true,
        limit: true,
        remaining: true,
        registration_opens_at: true,
        retry_after: true,
    })
    .strip()

const registrationErrorCodes = new Set([
    'event_not_found',
    'registration_closed',
    'registration_not_open',
    'capacity_conflict',
    'no_seats',
    'already_registered',
    'duplicate_participant',
    'representative_limit_exceeded',
    'idempotency_key_conflict',
    'invalid_registration_request',
    'rate_limited',
])
const registrationRequestIdPattern = /^EH-REQ-[a-f0-9]{24}$/

function sanitizeRegistrationDetails(details: unknown) {
    const parsed = registrationErrorDetailsSchema.safeParse(details)

    if (!parsed.success) {
        return undefined
    }

    const safeDetails = parsed.data

    if (
        safeDetails.emails !== undefined &&
        (safeDetails.emails.length > 5 ||
            !safeDetails.emails.every(
                (email) => zRegistrationParticipantRequest.shape.email.safeParse(email).success,
            ))
    ) {
        delete safeDetails.emails
    }

    return Object.keys(safeDetails).length > 0 ? safeDetails : undefined
}

function registrationErrorResponse(result: unknown, status: number) {
    const resultError =
        typeof result === 'object' && result !== null && 'error' in result
            ? result.error
            : undefined
    const error =
        typeof resultError === 'object' &&
        resultError !== null &&
        'error' in resultError &&
        typeof resultError.error === 'object'
            ? resultError.error
            : resultError
    const code =
        typeof error === 'object' &&
        error !== null &&
        'code' in error &&
        typeof error.code === 'string' &&
        registrationErrorCodes.has(error.code)
            ? error.code
            : 'registration_unavailable'
    const requestId =
        typeof error === 'object' &&
        error !== null &&
        'requestId' in error &&
        typeof error.requestId === 'string' &&
        registrationRequestIdPattern.test(error.requestId)
            ? error.requestId
            : undefined
    const responseBody: {
        error: { code: string; details?: Record<string, unknown>; requestId?: string }
    } = {
        error: { code },
    }

    if (requestId !== undefined) {
        responseBody.error.requestId = requestId
    }

    if (
        code !== 'registration_unavailable' &&
        typeof error === 'object' &&
        error !== null &&
        'details' in error
    ) {
        const safeDetails = sanitizeRegistrationDetails(error.details)

        if (safeDetails !== undefined) {
            responseBody.error.details = safeDetails
        }
    }

    return NextResponse.json(responseBody, { status, headers: privateHeaders })
}

async function readBody(request: NextRequest): Promise<unknown> {
    try {
        return await request.json()
    } catch {
        return null
    }
}

export async function handleRequestEmailCode(request: NextRequest) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    return emailCodeCommand(await readBody(request))
}

export async function emailCodeCommand(input: unknown) {
    const body = zRequestEmailCodeBody.safeParse(input)

    if (!body.success) {
        return errorResponse(422, 'invalid_email')
    }

    try {
        const result = await requestParticipantEmailCode(body.data)

        if (result.response?.status === 202 && result.error === undefined) {
            return emptyResponse(202)
        }

        if (result.response?.status === 429) {
            const response = errorResponse(429, 'rate_limited')
            const retryAfter = result.response.headers.get('retry-after')

            if (retryAfter !== null && /^\d+$/.test(retryAfter)) {
                response.headers.set('Retry-After', retryAfter)
            }
            return response
        }

        if (result.response?.status === 422) {
            return errorResponse(422, 'invalid_email')
        }
        return errorResponse(502, 'identity_unavailable')
    } catch {
        return errorResponse(502, 'identity_unavailable')
    }
}

export async function handleCreateSession(request: NextRequest) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    return createSessionCommand(await readBody(request))
}

export async function createSessionCommand(input: unknown) {
    const body = zCreateSessionBody.safeParse(input)

    if (!body.success) {
        return errorResponse(422, 'invalid_input')
    }

    try {
        const result = await createParticipantSession(body.data)

        const status = result.response?.status

        if (status === 401 || status === 422) {
            const parsed = zErrorResponse.safeParse(result.error)
            const code = parsed.data?.error.code

            if (code === 'invalid_code' || code === 'invalid_input') {
                return errorResponse(status, code)
            }
            return errorResponse(502, 'identity_unavailable')
        }

        if (result.response?.status !== 201 || result.error !== undefined) {
            return errorResponse(502, 'identity_unavailable')
        }

        const { expiresAt, token } = result.data
        // Cookie dates have second precision. Rounding down never extends the
        // server deadline; avoid relative Max-Age that could extend it in transit.
        const expires = new Date(Math.floor(Date.parse(expiresAt) / 1000) * 1000)

        if (!Number.isFinite(expires.getTime()) || expires.getTime() <= Date.now()) {
            return errorResponse(502, 'identity_unavailable')
        }

        const response = NextResponse.json(
            { authenticated: true, expiresAt },
            { status: 201, headers: privateHeaders },
        )
        response.cookies.set(participantSessionCookie, token, { ...cookieOptions(), expires })
        return response
    } catch {
        return errorResponse(502, 'identity_unavailable')
    }
}

export async function handleGetSession(request: NextRequest) {
    try {
        const result = await getParticipantSession(request.cookies)

        if (!result || result.response?.status === 401) {
            return errorResponse(401, 'unauthorized')
        }

        if (result.response?.status !== 200 || result.error !== undefined) {
            return errorResponse(502, 'identity_unavailable')
        }

        // Only the schema-validated current identity is public to this session;
        // raw API bodies and credentials never pass through this boundary.
        const { expiresAt, user } = result.data
        return NextResponse.json({ user, expiresAt }, { headers: privateHeaders })
    } catch {
        return errorResponse(502, 'identity_unavailable')
    }
}

export async function handleRevokeSession(request: NextRequest) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    return revokeSessionCommand(request.cookies)
}

export async function revokeSessionCommand(store?: SessionCookies) {
    try {
        const result = await revokeParticipantSession(store)

        if (
            !result ||
            result.response?.status === 401 ||
            (result.response?.status === 204 && result.error === undefined)
        ) {
            return clearSession(emptyResponse(204))
        }
    } catch {
        // Local logout remains possible, but the response must not confirm an
        // upstream revocation with an unknown outcome.
    }
    return clearSession(errorResponse(502, 'session_revoke_unconfirmed'))
}

export async function handleCreateRegistration(request: NextRequest) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    return createRegistrationCommand(
        await readBody(request),
        request.headers.get('idempotency-key'),
        request.headers.get(participantOwnerPreconditionHeader),
        request.cookies,
    )
}

export async function createRegistrationCommand(
    input: unknown,
    rawKey: unknown,
    rawOwner: unknown,
    store: SessionCookies,
) {
    const body = zCreateRegistrationGroupBody.safeParse(input)
    const key = zCreateRegistrationGroupHeaderIdempotencyKey.safeParse(rawKey ?? undefined)
    const owner = z.uuid().safeParse(rawOwner)

    if (!body.success || !key.success || key.data === undefined || key.data.trim() === '') {
        return errorResponse(422, 'invalid_registration_request')
    }

    if (!owner.success) {
        return errorResponse(428, 'participant_owner_precondition_required')
    }

    try {
        // The browser identity is only a consistency precondition. Symfony
        // authenticates this captured credential for both lookup and creation.
        const token = readParticipantSessionToken(store)

        if (token === null) {
            return errorResponse(401, 'unauthorized')
        }

        const session = await getParticipantSessionWithToken(token)

        if (session.response?.status === 401) {
            return errorResponse(401, 'unauthorized')
        }

        if (session.response?.status !== 200 || session.error !== undefined) {
            return errorResponse(502, 'identity_unavailable')
        }

        if (session.data.user.id !== owner.data) {
            return errorResponse(409, 'participant_owner_mismatch')
        }

        const result = await createParticipantRegistration(body.data, key.data, token)

        if (result.response?.status === 401) {
            return errorResponse(401, 'unauthorized')
        }

        if (
            (result.response?.status === 200 || result.response?.status === 201) &&
            result.error === undefined &&
            result.data !== undefined
        ) {
            return NextResponse.json(result.data, {
                status: result.response.status,
                headers: privateHeaders,
            })
        }

        const status = result.response?.status

        if (status === 404 || status === 409 || status === 422 || status === 429) {
            const response = registrationErrorResponse(result, status)
            const retryAfter = result.response?.headers.get('retry-after')

            if (
                status === 429 &&
                retryAfter !== null &&
                retryAfter !== undefined &&
                /^\d+$/.test(retryAfter) &&
                Number.isSafeInteger(Number(retryAfter)) &&
                Number(retryAfter) >= 1
            ) {
                response.headers.set('Retry-After', retryAfter)
            }
            return response
        }

        return errorResponse(502, 'registration_unavailable')
    } catch {
        return errorResponse(502, 'registration_unavailable')
    }
}

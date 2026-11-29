import type { NextRequest } from 'next/server'

import { zCreateSessionBody, zRequestEmailCodeBody } from '@repo/api/schemas'
import { NextResponse } from 'next/server'

import { clientEnvironment } from '#/env/client'
import {
    createParticipantSession,
    getParticipantSession,
    participantSessionCookie,
    requestParticipantEmailCode,
    revokeParticipantSession,
} from '#/server/participant-session'

import 'server-only'

const privateHeaders = { 'Cache-Control': 'no-store' }

function emptyResponse(status: number) {
    return new NextResponse(null, { status, headers: privateHeaders })
}

function errorResponse(status: number, code: string) {
    // Never serialize upstream errors: messages, details and validation failures
    // may contain submitted emails, codes, credentials or other private data.
    return NextResponse.json({ error: { code } }, { status, headers: privateHeaders })
}

function cookieOptions() {
    return {
        httpOnly: true,
        sameSite: 'lax' as const,
        path: '/',
        secure: new URL(clientEnvironment.NEXT_PUBLIC_FRONT_URL).protocol === 'https:',
    }
}

function clearSession(response: NextResponse) {
    response.cookies.set(participantSessionCookie, '', {
        ...cookieOptions(),
        expires: new Date(0),
        maxAge: 0,
    })
    return response
}

function isSameOrigin(request: NextRequest) {
    // The configured public URL also works behind HTTPS termination. Do not
    // derive this boundary from Host, request.url or X-Forwarded-* headers.
    // This is a browser Origin check, not authentication of an ingress hop.
    return request.headers.get('origin') === new URL(clientEnvironment.NEXT_PUBLIC_FRONT_URL).origin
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

    const body = zRequestEmailCodeBody.safeParse(await readBody(request))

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

    const body = zCreateSessionBody.safeParse(await readBody(request))

    if (!body.success) {
        return errorResponse(422, 'invalid_session_request')
    }

    try {
        const result = await createParticipantSession(body.data)

        if (result.response?.status === 401) {
            return errorResponse(401, 'invalid_code')
        }

        if (result.response?.status === 422) {
            return errorResponse(422, 'invalid_session_request')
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
            return clearSession(errorResponse(401, 'unauthorized'))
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

    try {
        const result = await revokeParticipantSession(request.cookies)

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

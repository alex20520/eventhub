import { headers } from 'next/headers'
import { NextResponse } from 'next/server'

import { clientEnvironment } from '#/env/client'
import { participantSessionCookie } from '#/server/participant-session'

import 'server-only'

export const privateHeaders = { 'Cache-Control': 'no-store' }
export const participantOwnerPreconditionHeader = 'x-participant-owner-id'

export function errorResponse(status: number, code: string) {
    // Тексты и детали upstream-ошибок могут содержать персональные данные и credential.
    return NextResponse.json({ error: { code } }, { status, headers: privateHeaders })
}

export function cookieOptions() {
    return {
        httpOnly: true,
        sameSite: 'lax' as const,
        path: '/',
        secure: new URL(clientEnvironment.NEXT_PUBLIC_FRONT_URL).protocol === 'https:',
    }
}

export function clearSession(response: NextResponse) {
    response.cookies.set(participantSessionCookie, '', {
        ...cookieOptions(),
        expires: new Date(0),
        maxAge: 0,
    })
    return response
}

export function isSameOrigin(request: Pick<Request, 'headers'>) {
    // За TLS-терминацией границу задаёт публичный URL, а не Host или forwarded-заголовки.
    return request.headers.get('origin') === new URL(clientEnvironment.NEXT_PUBLIC_FRONT_URL).origin
}

export async function hasActionOrigin() {
    return isSameOrigin({ headers: await headers() })
}

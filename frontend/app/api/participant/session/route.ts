import type { NextRequest } from 'next/server'

import { handleGetSession, handleRevokeSession } from '#/server/participant-session-handlers'

export async function GET(request: NextRequest) {
    return handleGetSession(request)
}

export async function DELETE(request: NextRequest) {
    return handleRevokeSession(request)
}

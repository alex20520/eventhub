import type { NextRequest } from 'next/server'

import { handleCreateSession } from '#/server/participant-session-handlers'

export async function POST(request: NextRequest) {
    return handleCreateSession(request)
}

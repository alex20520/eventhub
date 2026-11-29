import type { NextRequest } from 'next/server'

import { handleCreateRegistration } from '#/server/participant-session-handlers'

export async function POST(request: NextRequest) {
    return handleCreateRegistration(request)
}

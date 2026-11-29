import type { NextRequest } from 'next/server'

import { handleRequestEmailCode } from '#/server/participant-session-handlers'

export async function POST(request: NextRequest) {
    return handleRequestEmailCode(request)
}

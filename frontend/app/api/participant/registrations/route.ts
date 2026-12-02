import type { NextRequest } from 'next/server'

import { handleListCabinetRegistrations } from '#/server/cabinet-handlers'
import { handleCreateRegistration } from '#/server/participant-session-handlers'

export async function GET(request: NextRequest) {
    return handleListCabinetRegistrations(request)
}

export async function POST(request: NextRequest) {
    return handleCreateRegistration(request)
}

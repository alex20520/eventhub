import type { NextRequest } from 'next/server'

import { handleManagementEvents } from '#/server/cabinet-handlers'

export async function GET(request: NextRequest) {
    return handleManagementEvents(request)
}

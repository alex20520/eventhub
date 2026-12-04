import type { NextRequest } from 'next/server'

import { handleListCabinetEvents } from '#/server/cabinet-handlers'

export async function GET(request: NextRequest) {
    return handleListCabinetEvents(request)
}

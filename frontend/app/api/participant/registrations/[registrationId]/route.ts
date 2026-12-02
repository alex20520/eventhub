import type { NextRequest } from 'next/server'

import { handleGetCabinetRegistration } from '#/server/cabinet-handlers'

export async function GET(
    request: NextRequest,
    context: { params: Promise<{ registrationId: string }> },
) {
    const { registrationId } = await context.params
    return handleGetCabinetRegistration(request, registrationId)
}

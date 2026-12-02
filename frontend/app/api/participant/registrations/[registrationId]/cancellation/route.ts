import type { NextRequest } from 'next/server'

import { handleCancelCabinetRegistration } from '#/server/cabinet-handlers'

export async function POST(
    request: NextRequest,
    context: { params: Promise<{ registrationId: string }> },
) {
    const { registrationId } = await context.params
    return handleCancelCabinetRegistration(request, registrationId)
}

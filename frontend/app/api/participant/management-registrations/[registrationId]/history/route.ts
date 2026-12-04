import type { NextRequest } from 'next/server'

import { handleRegistrationHistory } from '#/server/cabinet-handlers'

export async function GET(
    request: NextRequest,
    { params }: { params: Promise<{ registrationId: string }> },
) {
    const { registrationId } = await params
    return handleRegistrationHistory(request, registrationId)
}

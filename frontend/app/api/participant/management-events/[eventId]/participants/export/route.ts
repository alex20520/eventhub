import type { NextRequest } from 'next/server'

import { handleParticipantExport } from '#/server/cabinet-handlers'

export async function GET(
    request: NextRequest,
    { params }: { params: Promise<{ eventId: string }> },
) {
    const { eventId } = await params
    return handleParticipantExport(request, eventId)
}

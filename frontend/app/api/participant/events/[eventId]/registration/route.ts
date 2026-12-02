import type { NextRequest } from 'next/server'

import { handleGetOwnActiveEventRegistration } from '#/server/cabinet-handlers'

export async function GET(request: NextRequest, context: { params: Promise<{ eventId: string }> }) {
    const { eventId } = await context.params
    return handleGetOwnActiveEventRegistration(request, eventId)
}

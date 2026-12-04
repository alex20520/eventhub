import type { NextRequest } from 'next/server'

import { handleGetCabinetEventRegistration } from '#/server/cabinet-handlers'

export async function GET(request: NextRequest, context: { params: Promise<{ groupId: string }> }) {
    const { groupId } = await context.params
    return handleGetCabinetEventRegistration(request, groupId)
}

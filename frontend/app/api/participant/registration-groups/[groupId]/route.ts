import type { NextRequest } from 'next/server'

import { handleGetCabinetRegistrationGroup } from '#/server/cabinet-handlers'

export async function GET(request: NextRequest, context: { params: Promise<{ groupId: string }> }) {
    const { groupId } = await context.params
    return handleGetCabinetRegistrationGroup(request, groupId)
}

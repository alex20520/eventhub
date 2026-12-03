import type { NextRequest } from 'next/server'

import { handleCreateGroupPayment } from '#/server/checkout-payment-handler'

export async function POST(
    request: NextRequest,
    context: { params: Promise<{ groupId: string }> },
) {
    const { groupId } = await context.params
    return handleCreateGroupPayment(request, groupId)
}

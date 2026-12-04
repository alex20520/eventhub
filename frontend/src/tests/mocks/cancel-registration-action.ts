import { zCancelRegistrationResponse } from '@repo/api/schemas'

import { actionResult } from '#/server/action-result'

export async function cancelRegistrationAction(id: string, key: string, owner: string) {
    const response = await fetch(`/api/participant/registrations/${id}/cancellation`, {
        method: 'POST',
        cache: 'no-store',
        headers: { 'Idempotency-Key': key, 'x-participant-owner-id': owner },
    })
    return actionResult(response, zCancelRegistrationResponse)
}

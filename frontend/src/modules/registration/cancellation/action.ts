'use server'

import { zCancelRegistrationResponse } from '@repo/api/schemas'

import { actionResult, invalidActionOrigin } from '#/server/action-result'
import { cancelCabinetPlace } from '#/server/cabinet-handlers'
import { hasActionOrigin } from '#/server/participant-http'

export async function cancelRegistrationAction(
    registrationId: string,
    key: string,
    ownerUserId: string,
) {
    if (!(await hasActionOrigin())) {
        return invalidActionOrigin
    }

    const response = await cancelCabinetPlace(registrationId, key, ownerUserId)
    return actionResult(response, zCancelRegistrationResponse)
}

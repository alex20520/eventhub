import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { zGroupPaymentStatusResponse } from '@repo/api/schemas'

import { participantGet } from '#/modules/participant-session/participant-get'

export async function readRegistrationStatus(
    session: ParticipantReadSession,
    {
        eventId,
        groupId,
    }: {
        eventId: string
        groupId: string
    },
) {
    const response = await participantGet(
        session,
        `/api/participant/registration-groups/${encodeURIComponent(groupId)}/payment-status`,
    )

    if (response?.status !== 200) {
        throw new Error('registration_status_unavailable')
    }

    const data = zGroupPaymentStatusResponse.parse(await response.json())

    if (data.groupId !== groupId || data.eventId !== eventId) {
        throw new Error('registration_status_mismatch')
    }

    return data
}

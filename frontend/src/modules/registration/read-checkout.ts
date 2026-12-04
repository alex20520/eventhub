import type { Locale } from '#/i18n/messages'
import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { participantGet } from '#/modules/participant-session/participant-get'
import { checkoutSnapshotSchema } from '#/modules/registration/checkout-snapshot'

export async function readCheckout(
    session: ParticipantReadSession,
    {
        groupId,
        locale,
    }: {
        groupId: string
        locale: Locale
    },
) {
    const search = new URLSearchParams({ locale })
    const response = await participantGet(
        session,
        `/api/participant/registration-groups/${encodeURIComponent(groupId)}/checkout?${search}`,
    )

    if (response?.status === 404) {
        return null
    }

    if (response?.status !== 200) {
        throw new Error('checkout_read_failed')
    }

    const snapshot = checkoutSnapshotSchema.parse(await response.json())

    if (snapshot.groupId !== groupId) {
        throw new Error('checkout_resource_mismatch')
    }
    return snapshot
}

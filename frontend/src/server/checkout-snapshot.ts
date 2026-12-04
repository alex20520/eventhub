import type { Locale } from '#/i18n/messages'
import type { getParticipantCabinet } from '#/server/cabinet-adapter'

import { assembleCheckoutSnapshot } from '#/modules/registration/checkout-snapshot'

import 'server-only'

export async function readCheckoutSnapshot(
    cabinet: Awaited<ReturnType<typeof getParticipantCabinet>>,
    locale: Locale,
    groupId: string,
) {
    const [group, status] = await Promise.all([
        cabinet.getRegistrationGroup(locale, groupId),
        cabinet.getGroupPaymentStatus(groupId),
    ])

    const results = [group, status]
    const failure =
        results.find((result) => result.response?.status === 401) ??
        results.find((result) => result.response?.status !== 200 || result.error !== undefined)

    if (failure) {
        return { data: undefined, error: failure.error, response: failure.response }
    }

    if (!group.data || !status.data) {
        throw new Error('checkout_read_failed')
    }

    return {
        data: assembleCheckoutSnapshot(groupId, group.data.group, status.data),
        response: status.response,
        error: undefined,
    }
}

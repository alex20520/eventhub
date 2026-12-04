import type { Locale } from '#/i18n/messages'
import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { zErrorResponse } from '@repo/api/schemas'

import { parseDetail } from '#/modules/cabinet/detail'
import { participantGet } from '#/modules/participant-session/participant-get'

const detailCollections = {
    event: 'event-registrations',
    group: 'registration-groups',
    place: 'registrations',
}

export async function readCabinetDetail(
    session: ParticipantReadSession,
    {
        kind,
        locale,
        resourceId,
        signal,
    }: {
        kind: 'event' | 'group' | 'place'
        locale: Locale
        resourceId: string
        signal: AbortSignal
    },
) {
    const collection = detailCollections[kind]
    const missingCode = kind === 'place' ? 'registration_not_found' : 'registration_group_not_found'
    const search = new URLSearchParams({ locale })
    const response = await participantGet(
        session,
        `/api/participant/${collection}/${encodeURIComponent(resourceId)}?${search}`,
        { signal },
    )

    if (response?.status === 404) {
        const error = zErrorResponse.safeParse(await response.json())

        if (error.success && error.data.error.code === missingCode) {
            return null
        }
    }

    if (response?.status !== 200) {
        throw new Error('cabinet_detail_read_failed')
    }

    return parseDetail(await response.json(), kind, resourceId)
}

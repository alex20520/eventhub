'use client'

import type { Locale } from '#/i18n/messages'

import { useQuery } from '@tanstack/react-query'

import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { readCancellationPreview } from '#/modules/registration/cancellation/read-cancellation-preview'

export function useCabinetCancellationPreview(
    registrationId: string,
    locale: Locale,
    readPreview = readCancellationPreview,
    scope = 'cabinet',
) {
    const session = useParticipantSession()
    const { ownerUserId } = session
    const query = useQuery({
        queryKey:
            scope === 'cabinet'
                ? participantKeys.preview(ownerUserId, locale, registrationId)
                : [...participantKeys.preview(ownerUserId, locale, registrationId), scope],
        retry: false,
        staleTime: 0,
        gcTime: 0,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
        queryFn: async (context) => readPreview(session, { locale, registrationId, context }),
    })

    return query
}

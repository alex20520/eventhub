'use client'

import type { Locale } from '#/i18n/messages'

import { useQuery } from '@tanstack/react-query'

import { readCancellationPreview } from '#/modules/cabinet/read-cancellation-preview'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'

export function useCabinetCancellationPreview(registrationId: string, locale: Locale) {
    const session = useParticipantSession()
    const { ownerUserId } = session
    const query = useQuery({
        queryKey: participantKeys.preview(ownerUserId, locale, registrationId),
        retry: false,
        staleTime: 0,
        gcTime: 0,
        refetchOnWindowFocus: false,
        refetchOnReconnect: false,
        queryFn: async (context) =>
            readCancellationPreview(session, { locale, registrationId, context }),
    })

    return query
}

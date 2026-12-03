'use client'

import type { Locale } from '#/i18n/messages'

import { zErrorResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import { useParticipantSession } from '#/modules/participant-session/session-context'

export function useCabinetCancellationPreview(registrationId: string, locale: Locale) {
    const { ownerUserId, runProtected } = useParticipantSession()
    const [client] = useState(() => new QueryClient())
    const query = useQuery(
        {
            queryKey: ['cabinet-cancellation-preview', ownerUserId, locale, registrationId],
            retry: false,
            gcTime: 0,
            refetchOnWindowFocus: false,
            refetchOnReconnect: false,
            queryFn: async (context) => {
                const search = new URLSearchParams({ locale })
                const response = await runProtected(ownerUserId, async () =>
                    fetch(
                        `/api/participant/registrations/${encodeURIComponent(registrationId)}?${search}`,
                        {
                            method: 'GET',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: { 'x-participant-owner-id': ownerUserId },
                            // До проверки сессии StrictMode может переподключить observer.
                            signal: context.signal,
                        },
                    ),
                )

                if (response?.status === 404) {
                    const error = zErrorResponse.safeParse(await response.json())

                    if (error.success && error.data.error.code === 'registration_not_found') {
                        return null
                    }
                }

                if (response?.status !== 200) {
                    throw new Error('cabinet_cancellation_preview_failed')
                }

                const { registration } = zMyRegistrationResponse.parse(await response.json())

                if (registration.registrationId !== registrationId) {
                    throw new Error('cabinet_cancellation_preview_failed')
                }

                return registration
            },
        },
        client,
    )

    return query
}

'use client'

import type { MyRegistrationResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zErrorResponse, zMyRegistrationResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'

export function CabinetPlaceReader({
    initialData,
    locale,
    registrationId,
}: {
    initialData?: MyRegistrationResponse
    locale: Locale
    registrationId: string
}) {
    const session = useParticipantSession()

    return (
        <CabinetPlaceReading
            key={`${session.ownerUserId}:${locale}:${registrationId}`}
            initialData={initialData}
            locale={locale}
            registrationId={registrationId}
        />
    )
}

function CabinetPlaceReading({
    initialData,
    locale,
    registrationId,
}: Parameters<typeof CabinetPlaceReader>[0]) {
    const labels = getMessages(locale).cabinet
    const { ownerUserId, runProtected } = useParticipantSession()
    const [client] = useState(() => new QueryClient())
    const query = useQuery(
        {
            queryKey: ['cabinet-place', ownerUserId, locale, registrationId],
            initialData,
            initialDataUpdatedAt: 0,
            enabled: false,
            retry: false,
            gcTime: 0,
            queryFn: async ({ signal }) => {
                const search = new URLSearchParams({ locale })
                const response = await runProtected(ownerUserId, async () =>
                    fetch(
                        `/api/participant/registrations/${encodeURIComponent(registrationId)}?${search}`,
                        {
                            method: 'GET',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: { 'x-participant-owner-id': ownerUserId },
                            signal,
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
                    throw new Error('cabinet_place_read_failed')
                }

                const data = zMyRegistrationResponse.parse(await response.json())

                if (data.registration.registrationId !== registrationId) {
                    throw new Error('cabinet_place_read_failed')
                }

                return data
            },
        },
        client,
    )

    useEffect(() => () => client.clear(), [client])

    const { data } = query
    const hasData = data !== undefined && data !== null
    const failed = query.isError || query.data === undefined
    const announcement =
        query.dataUpdatedAt > 0 && !query.isError && !query.isFetching ? labels.place.updated : ''

    return (
        <div className="grid gap-6" aria-busy={query.isFetching}>
            {failed ? <p role="alert">{hasData ? labels.refreshFailed : labels.failed}</p> : null}
            {query.data === null ? <p role="status">{labels.unavailable}</p> : null}
            {hasData ? <CabinetPlace item={data.registration} locale={locale} /> : null}
            <p role="status" className="sr-only">
                {announcement}
            </p>
            <Button
                type="button"
                variant="outline"
                className="justify-self-start"
                loading={query.isFetching}
                focusableWhenDisabled
                onClick={() => {
                    query.refetch().catch(() => undefined)
                }}
            >
                {query.isFetching ? labels.place.refreshing : labels.place.refresh}
            </Button>
        </div>
    )
}

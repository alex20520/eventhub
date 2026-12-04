'use client'

import type { RegistrationHistoryPage } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zRegistrationHistoryPage } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { participantHref } from '#/modules/management/participant-query'
import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'

export type HistorySnapshot = 'forbidden' | 'missing' | RegistrationHistoryPage

export function RegistrationHistoryReader({
    listPage,
    locale,
    page,
    registrationId,
    status,
}: {
    listPage: number
    locale: Locale
    page: number
    registrationId: string
    status: string
}) {
    const session = useParticipantSession()
    const { cabinet, management: labels } = getMessages(locale)
    const query = useQuery<HistorySnapshot>({
        queryKey: participantKeys.registrationHistory(
            session.ownerUserId,
            locale,
            registrationId,
            page,
        ),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnReconnect: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        queryFn: async ({ signal }) => {
            const search = new URLSearchParams({ locale, page: String(page) })
            const response = await participantGet(
                session,
                `/api/participant/management-registrations/${encodeURIComponent(registrationId)}/history?${search}`,
                { signal },
            )

            if (response?.status === 403) {
                return 'forbidden'
            }

            if (response?.status === 404) {
                return 'missing'
            }

            if (response?.status !== 200) {
                throw new Error('registration_history_failed')
            }
            return zRegistrationHistoryPage.parse(await response.json())
        },
    })
    const seat = typeof query.data === 'object' ? query.data.registration : undefined
    return (
        <div className="grid gap-4" aria-busy={query.isFetching}>
            <h1 className="font-display text-3xl">{seat?.event.title ?? labels.participant}</h1>
            {query.isPending && <p role="status">{cabinet.place.refreshing}</p>}
            {query.isError && <p role="alert">{seat ? cabinet.refreshFailed : cabinet.failed}</p>}
            {query.data === 'forbidden' && <p role="alert">{labels.forbidden}</p>}
            {query.data === 'missing' && <p role="alert">{cabinet.unavailable}</p>}
            {seat && (
                <>
                    <p>
                        {seat.participant.name} · {seat.participant.email}
                    </p>
                    <p>
                        {labels.statusLabel} · {labels.statuses[seat.status]}
                    </p>
                    <Link
                        prefetch={false}
                        href={participantHref('admin', locale, seat.eventId, listPage, status)}
                    >
                        {labels.participants}
                    </Link>
                </>
            )}
            <Button
                type="button"
                variant="outline"
                loading={query.isFetching}
                className="justify-self-start"
                onClick={() => {
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {query.isError ? cabinet.retryRead : cabinet.place.refresh}
            </Button>
        </div>
    )
}

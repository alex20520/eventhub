'use client'

import type { Locale } from '#/i18n/messages'
import type { ParticipantsSnapshot, Scope } from '#/modules/management/participant-query'

import { zManagementParticipants } from '@repo/api/schemas'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { participantHref, statuses } from '#/modules/management/participant-query'
import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'

export function ManagementParticipantsReader({
    eventId,
    locale,
    page,
    scope,
    status,
}: {
    eventId: string
    locale: Locale
    page: number
    scope: Scope
    status: string
}) {
    const session = useParticipantSession()
    const labels = getMessages(locale).management
    const href = (n: number, filter = status) => participantHref(scope, locale, eventId, n, filter)
    const query = useQuery<ParticipantsSnapshot>({
        queryKey: participantKeys.managementParticipants(
            session.ownerUserId,
            scope,
            locale,
            eventId,
            page,
            status,
        ),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnReconnect: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        queryFn: async ({ signal }) => {
            const search = new URLSearchParams({ scope, locale, page: String(page), status })
            const response = await participantGet(
                session,
                `/api/participant/management-events/${encodeURIComponent(eventId)}/participants?${search}`,
                { signal },
            )

            if (response?.status === 403) {
                return 'forbidden'
            }

            if (response?.status === 404) {
                return 'missing'
            }

            if (response?.status !== 200) {
                throw new Error('management_participants_failed')
            }
            return zManagementParticipants.parse(await response.json())
        },
    })
    const { data } = query
    return (
        <div className="grid gap-4" aria-busy={query.isFetching}>
            {query.isError && <p role="alert">{labels.participantsFailed}</p>}
            {data === 'missing' && <p role="alert">{labels.missingEvent}</p>}
            {data === 'forbidden' && <p role="alert">{labels.forbidden}</p>}
            {typeof data === 'object' && (
                <>
                    <h2>{data.event.title}</h2>
                    {data.event.warning && (
                        <p>
                            {labels.conflict} ({data.event.occupiedSeats} / {data.event.capacity})
                        </p>
                    )}
                    <nav aria-label={labels.statusLabel} className="flex flex-wrap gap-3">
                        {([...statuses, 'all'] as const).map((value) => (
                            <Link
                                key={value}
                                aria-current={status === value ? 'page' : undefined}
                                prefetch={false}
                                href={href(1, value)}
                            >
                                {value === 'all' ? labels.all : labels.statuses[value]}
                            </Link>
                        ))}
                    </nav>
                    {data.items.length > 0 ? (
                        <ul>
                            {data.items.map((seat) => (
                                <li key={seat.registrationId}>
                                    {seat.participantName} · {seat.participantEmail} ·{' '}
                                    {labels.statuses[seat.status]}
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p>{labels.emptyParticipants}</p>
                    )}
                    <nav aria-label={labels.pagination} className="flex gap-4">
                        {page > 1 && (
                            <Link
                                prefetch={false}
                                href={href(data.items.length > 0 ? page - 1 : 1)}
                            >
                                {data.items.length > 0 ? labels.previous : labels.first}
                            </Link>
                        )}
                        {page * data.pagination.pageSize < data.pagination.totalItems && (
                            <Link prefetch={false} href={href(page + 1)}>
                                {labels.next}
                            </Link>
                        )}
                    </nav>
                </>
            )}
            <button
                type="button"
                disabled={query.isFetching}
                onClick={() => {
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {labels.refreshParticipants}
            </button>
        </div>
    )
}

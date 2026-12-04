'use client'

import type { ManagementEvents } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zManagementEvents } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'

export function ManagementEventsReader({
    bitrixAdminUrl,
    locale,
    page,
    scope,
}: {
    bitrixAdminUrl?: string
    locale: Locale
    page: number
    scope: 'admin' | 'organizer'
}) {
    const session = useParticipantSession()
    const { management: labels } = getMessages(locale)
    const query = useQuery<ManagementEvents | null>({
        queryKey: participantKeys.managementEvents(session.ownerUserId, scope, locale, page),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        refetchOnReconnect: false,
        queryFn: async ({ signal }) => {
            const search = new URLSearchParams({ scope, locale, page: String(page) })
            const response = await participantGet(
                session,
                `/api/participant/management-events?${search}`,
                { signal },
            )

            if (response?.status === 403) {
                return null
            }

            if (response?.status !== 200) {
                throw new Error('management_events_read_failed')
            }
            return zManagementEvents.parse(await response.json())
        },
    })
    const { data } = query
    const base = localizedPath(`/${scope}`, locale)
    const href = (n: number) => (n === 1 ? base : `${base}?page=${n}`)

    return (
        <div className="grid gap-6" aria-busy={query.isFetching}>
            {query.isPending && <p role="status">{labels.loading}</p>}
            {query.isError && <p role="alert">{data ? labels.refreshFailed : labels.failed}</p>}
            {data === null && <p role="alert">{labels.forbidden}</p>}
            {data && (
                <>
                    {data.items.length === 0 ? (
                        <p>
                            {scope === 'organizer' && data.pagination.totalItems === 0
                                ? labels.unassigned
                                : labels.empty}
                        </p>
                    ) : (
                        <ul className="grid gap-4">
                            {data.items.map((event) => (
                                <li key={event.eventId}>
                                    <h2>{event.title}</h2>
                                    <Link
                                        prefetch={false}
                                        href={localizedPath(
                                            `/${scope}/events/${encodeURIComponent(event.eventId)}/participants`,
                                            locale,
                                        )}
                                    >
                                        {labels.participants}
                                    </Link>
                                    <time dateTime={event.startsAt}>
                                        {new Intl.DateTimeFormat(locale, {
                                            dateStyle: 'long',
                                            timeStyle: 'short',
                                            timeZone: event.timezone,
                                        }).format(new Date(event.startsAt))}{' '}
                                        · {event.timezone}
                                    </time>
                                    {!event.published && <p>{labels.unpublished}</p>}
                                    {event.warning && (
                                        <p>
                                            {labels.conflict} ({event.warning.occupiedSeats} /{' '}
                                            {event.warning.capacity}). {labels.available}:{' '}
                                            {event.availability.availableSeats}.{' '}
                                            {bitrixAdminUrl !== undefined &&
                                                bitrixAdminUrl !== '' && (
                                                    <a
                                                        href={bitrixAdminUrl}
                                                        referrerPolicy="no-referrer"
                                                        className="underline"
                                                    >
                                                        {labels.openBitrix}
                                                    </a>
                                                )}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    <nav aria-label={labels.pagination} className="flex gap-4">
                        {page > 1 && data.items.length === 0 && data.pagination.totalItems > 0 ? (
                            <Link prefetch={false} href={base}>
                                {labels.first}
                            </Link>
                        ) : (
                            page > 1 && (
                                <Link prefetch={false} href={href(page - 1)}>
                                    {labels.previous}
                                </Link>
                            )
                        )}
                        {page * data.pagination.pageSize < data.pagination.totalItems && (
                            <Link prefetch={false} href={href(page + 1)}>
                                {labels.next}
                            </Link>
                        )}
                    </nav>
                </>
            )}
            <Button
                type="button"
                variant="outline"
                className="justify-self-start"
                loading={query.isFetching}
                onClick={() => {
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {query.isError ? labels.retry : labels.refresh}
            </Button>
        </div>
    )
}

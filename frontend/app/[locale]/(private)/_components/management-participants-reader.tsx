'use client'

import type { Locale } from '#/i18n/messages'
import type { ParticipantsSnapshot, Scope } from '#/modules/management/participant-query'

import { zManagementParticipants } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { participantHref, statuses } from '#/modules/management/participant-query'
import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'

import { ManagementCapacityWarning } from './management-capacity-warning'
import { ManagementParticipantTable } from './management-participant-table'

export function ManagementParticipantsReader({
    bitrixAdminUrl,
    eventId,
    locale,
    page,
    scope,
    status,
}: {
    bitrixAdminUrl?: string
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
    const selected = status.split(',')
    return (
        <div className="grid gap-4" aria-busy={query.isFetching}>
            {query.isPending && <p role="status">{labels.participantsLoading}</p>}
            {query.isError && (
                <p role="alert">
                    {typeof data === 'object'
                        ? labels.participantsStale
                        : labels.participantsFailed}
                </p>
            )}
            {data === 'missing' && <p role="alert">{labels.missingEvent}</p>}
            {data === 'forbidden' && <p role="alert">{labels.forbidden}</p>}
            {typeof data === 'object' && (
                <>
                    <h2>{data.event.title}</h2>
                    <ManagementCapacityWarning event={data.event} {...{ locale, bitrixAdminUrl }} />
                    <nav aria-label={labels.statusLabel} className={`
                        flex flex-wrap gap-3
                        [&_a]:inline-flex [&_a]:min-h-11 [&_a]:items-center
                    `}>
                        {statuses.map((value) => {
                            const active = selected.includes(value)
                            const next = statuses.filter((item) =>
                                item === value ? !active : selected.includes(item),
                            )
                            return (
                                <Link
                                    key={value}
                                    aria-current={active ? 'true' : undefined}
                                    className={active ? 'font-bold underline' : undefined}
                                    prefetch={false}
                                    href={href(1, next.join(',') || 'all')}
                                >
                                    {labels.statuses[value]}
                                </Link>
                            )
                        })}
                        <Link
                            prefetch={false}
                            aria-current={status === 'all' ? 'true' : undefined}
                            href={href(1, 'all')}
                        >
                            {labels.all}
                        </Link>
                        {status !== 'confirmed' && (
                            <Link prefetch={false} href={href(1, 'confirmed')}>
                                {labels.reset}
                            </Link>
                        )}
                    </nav>
                    {data.items.length > 0 ? (
                        <ManagementParticipantTable {...{ data, locale, scope, page, status }} />
                    ) : (
                        <p>{labels.emptyParticipants}</p>
                    )}
                    <nav aria-label={labels.pagination} className={`
                            flex gap-4
                            [&_a]:inline-flex [&_a]:min-h-11 [&_a]:items-center
                        `}>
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
            <Button
                variant="outline"
                className="justify-self-start"
                type="button"
                disabled={query.isFetching}
                onClick={() => {
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {labels.refreshParticipants}
            </Button>
        </div>
    )
}

'use client'

import type { ManagementEvents } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zManagementEvents } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { NumberedPagination } from '@repo/core/pagination'
import { TypographyPreset } from '@repo/core/typography'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { RefreshCwIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { denyManagementAccess } from '#/modules/management/deny-access'
import { EventsTable } from '#/modules/management/events-table'
import { EventsWorkspace } from '#/modules/management/events-workspace'
import { ManagementScreenHeader } from '#/modules/management/screen-header'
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
    const client = useQueryClient()
    const session = useParticipantSession()
    const { cabinet, management: labels } = getMessages(locale)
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
                denyManagementAccess(client, session.ownerUserId, scope)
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

    const emptyPage = data?.items.length === 0
    const totalPages = data
        ? Math.max(1, Math.ceil(data.pagination.totalItems / data.pagination.pageSize))
        : 1
    const number = new Intl.NumberFormat(locale)

    return (
        <EventsWorkspace {...{ locale, scope }} currentPage="events">
            <ManagementScreenHeader
                eyebrow={labels.workspace[scope]}
                title={labels[scope]}
                description={labels.eventsDescription[scope]}
                actions={
                    query.isError && (
                        <Button
                            type="button"
                            variant="outline"
                            size="default"
                            className={`
                                w-full
                                sm:w-auto
                            `}
                            loading={query.isFetching}
                            onClick={() => {
                                void query.refetch({ cancelRefetch: false })
                            }}
                        >
                            <RefreshCwIcon aria-hidden="true" />
                            {labels.retry}
                        </Button>
                    )
                }
            />
            <div className="grid min-w-0 gap-4" aria-busy={query.isFetching}>
                {query.isPending && (
                    <TypographyPreset
                        as="p"
                        preset="body"
                        role="status"
                        className="rounded-md border bg-card p-6 text-muted-foreground"
                    >
                        {labels.loading}
                    </TypographyPreset>
                )}
                {query.isError && (
                    <TypographyPreset as="p" preset="body" role="alert" className={`
                        rounded-sm border border-warning/30 bg-warning-soft p-4 text-warning
                    `}>
                        {data ? labels.refreshFailed : labels.failed}
                    </TypographyPreset>
                )}
                {data === null && (
                    <TypographyPreset
                        as="p"
                        preset="body"
                        role="alert"
                        className="rounded-md border bg-card p-6"
                    >
                        {labels.forbidden}
                    </TypographyPreset>
                )}
                {data && (
                    <section className="min-w-0 overflow-hidden rounded-md border bg-card">
                        {emptyPage ? (
                            <TypographyPreset
                                as="p"
                                preset="body"
                                className="px-6 py-10 text-muted-foreground"
                            >
                                {scope === 'organizer' && data.pagination.totalItems === 0
                                    ? labels.unassigned
                                    : labels.empty}
                            </TypographyPreset>
                        ) : (
                            <EventsTable
                                {...{ bitrixAdminUrl, locale, scope }}
                                items={data.items}
                            />
                        )}
                        <div className="border-t px-4 py-3 text-muted-foreground">
                            <TypographyPreset as="p" preset="body">
                                {labels.totalEvents}:{' '}
                                <TypographyPreset
                                    as="span"
                                    preset="label"
                                    className="text-foreground tabular-nums"
                                >
                                    {number.format(data.pagination.totalItems)}
                                </TypographyPreset>
                            </TypographyPreset>
                            <NumberedPagination
                                page={page}
                                totalPages={totalPages}
                                hrefForPage={href}
                                label={labels.pagination}
                                previousLabel={labels.previous}
                                nextLabel={labels.next}
                                pageLabel={(value) =>
                                    cabinet.pagePosition
                                        .replace('{page}', number.format(value))
                                        .replace('{pages}', number.format(totalPages))
                                }
                                prefetch={false}
                            />
                        </div>
                    </section>
                )}
            </div>
        </EventsWorkspace>
    )
}

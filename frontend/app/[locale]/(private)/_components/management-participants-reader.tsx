'use client'

import type { ComponentProps } from 'react'

import type { Locale } from '#/i18n/messages'
import type { ParticipantsSnapshot, Scope } from '#/modules/management/participant-query'

import { zManagementParticipants } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { cn } from '@repo/core/cn'
import { NumberedPagination } from '@repo/core/pagination'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { RefreshCwIcon, TriangleAlertIcon } from 'lucide-react'
import Link from 'next/link'
import { useSearchParams } from 'next/navigation'

import { getMessages } from '#/i18n/messages'
import { ManagementCapacityWarning } from '#/modules/management/capacity-warning'
import { denyManagementAccess } from '#/modules/management/deny-access'
import { EventsWorkspace } from '#/modules/management/events-workspace'
import { OccupancySummaryLink } from '#/modules/management/occupancy-summary-link'
import { ParticipantOverview } from '#/modules/management/participant-overview'
import {
    managementPage,
    participantHref,
    selectedStatus,
} from '#/modules/management/participant-query'
import { ParticipantStatusFilter } from '#/modules/management/participant-status-filter'
import { ManagementScreenHeader } from '#/modules/management/screen-header'
import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { ManagementExport } from '@/[locale]/(private)/_components/management-export'
import { ManagementParticipantTable } from '@/[locale]/(private)/_components/management-participant-table'

function ListLink({
    href,
    ...props
}: Omit<ComponentProps<typeof Link>, 'href'> & { href: string }) {
    return (
        <Link
            {...props}
            href={href}
            prefetch={false}
            onNavigate={(event) => {
                event.preventDefault()
                globalThis.history.pushState(null, '', href)
            }}
        />
    )
}

export function ManagementParticipantsReader({
    bitrixAdminUrl,
    eventId,
    locale,
    scope,
}: {
    bitrixAdminUrl?: string
    eventId: string
    locale: Locale
    scope: Scope
}) {
    const client = useQueryClient()
    const session = useParticipantSession()
    const { cabinet, management: labels } = getMessages(locale)
    const searchParams = useSearchParams()
    const page = managementPage(searchParams?.get('page'))
    const status = selectedStatus(searchParams?.get('status') ?? undefined)
    const href = (n: number, filter = status ?? 'confirmed') =>
        participantHref(scope, locale, eventId, n, filter)
    const queryKey = participantKeys.managementParticipants(
        session.ownerUserId,
        scope,
        locale,
        eventId,
        page,
        status ?? '',
    )
    const query = useQuery<ParticipantsSnapshot>({
        queryKey,
        enabled: status !== null,
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnReconnect: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        queryFn: async ({ signal }) => {
            const search = new URLSearchParams({
                scope,
                locale,
                page: String(page),
                status: status ?? '',
            })
            const response = await participantGet(
                session,
                `/api/participant/management-events/${encodeURIComponent(eventId)}/participants?${search}`,
                { signal },
            )

            if (response?.status === 403) {
                denyManagementAccess(client, session.ownerUserId, scope, eventId)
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

    const snapshot = typeof data === 'object' ? data : undefined
    const eventDate = snapshot
        ? new Intl.DateTimeFormat(locale, {
              dateStyle: 'long',
              timeStyle: 'short',
              timeZone: snapshot.event.timezone,
          }).format(new Date(snapshot.event.startsAt))
        : undefined
    const totalPages = snapshot
        ? Math.max(1, Math.ceil(snapshot.pagination.totalItems / snapshot.pagination.pageSize))
        : 1
    const emptyPage = snapshot?.items.length === 0
    const rangeStart = snapshot && !emptyPage ? (page - 1) * snapshot.pagination.pageSize + 1 : 0
    const rangeEnd = snapshot && !emptyPage ? rangeStart + snapshot.items.length - 1 : 0
    const number = new Intl.NumberFormat(locale)

    return (
        <EventsWorkspace {...{ locale, scope }} currentPage="participants">
            <ManagementScreenHeader
                eyebrow={labels.workspace[scope]}
                title={snapshot?.event.title ?? labels.participants}
                description={
                    snapshot && (
                        <>
                            <time dateTime={snapshot.event.startsAt}>{eventDate}</time> ·{' '}
                            {snapshot.event.timezone}
                        </>
                    )
                }
                actions={
                    query.isError && (
                        <Button
                            variant="outline"
                            type="button"
                            className={`
                                w-full shrink-0
                                sm:w-auto
                            `}
                            loading={query.isFetching}
                            disabled={status === null}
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
            <div
                className={cn(typographyPresetVariants({ preset: 'body' }), 'grid min-w-0 gap-4')}
                aria-busy={query.isFetching}
            >
                {status === null && (
                    <div role="alert" className="rounded-md border bg-card p-6">
                        <p>{labels.invalidStatus}</p>
                        <ListLink
                            className="inline-flex min-h-11 items-center text-primary underline"
                            href={href(1, 'confirmed')}
                        >
                            {labels.reset}
                        </ListLink>
                    </div>
                )}
                {status !== null && snapshot && (
                    <>
                        {snapshot.event.warning && (
                            <div role="alert" className={`
                                flex items-start gap-3 rounded-sm border border-warning/30
                                bg-warning-soft p-4 text-warning
                            `}>
                                <TriangleAlertIcon aria-hidden="true" className="size-5 shrink-0" />
                                <div className="min-w-0">
                                    <h2 className="mb-1 font-bold">{labels.capacityConflict}</h2>
                                    <ManagementCapacityWarning
                                        event={snapshot.event}
                                        {...{ locale, bitrixAdminUrl }}
                                    />
                                </div>
                            </div>
                        )}
                        <ParticipantOverview data={snapshot} locale={locale} />
                        <OccupancySummaryLink event={snapshot.event} locale={locale} />
                    </>
                )}
                {status !== null && data !== 'missing' && data !== 'forbidden' && (
                    <div>
                        <ManagementExport
                            key={JSON.stringify([session.ownerUserId, scope, eventId])}
                            available={typeof data === 'object'}
                            {...{ scope, eventId, status, locale }}
                            onForbidden={() => {
                                denyManagementAccess(client, session.ownerUserId, scope, eventId)
                            }}
                        />
                    </div>
                )}
                {status !== null && query.isPending && (
                    <p
                        role="status"
                        className="rounded-md border bg-card p-6 text-muted-foreground"
                    >
                        {labels.participantsLoading}
                    </p>
                )}
                {query.isError && (
                    <p role="alert" className={`
                        rounded-sm border border-warning/30 bg-warning-soft p-4 text-warning
                    `}>
                        {typeof data === 'object'
                            ? labels.participantsStale
                            : labels.participantsFailed}
                    </p>
                )}
                {data === 'missing' && (
                    <p role="alert" className="rounded-md border bg-card p-6">
                        {labels.missingEvent}
                    </p>
                )}
                {data === 'forbidden' && (
                    <p role="alert" className="rounded-md border bg-card p-6">
                        {labels.forbidden}
                    </p>
                )}
                {status !== null && data !== 'missing' && data !== 'forbidden' && (
                    <ParticipantStatusFilter {...{ eventId, locale, scope, status }} />
                )}
                {status !== null && snapshot && (
                    <section
                        aria-label={labels.participants}
                        className="min-w-0 overflow-hidden rounded-md border bg-card"
                    >
                        {!emptyPage ? (
                            <ManagementParticipantTable
                                data={snapshot}
                                {...{ locale, scope, page, status }}
                            />
                        ) : (
                            <p className="px-6 py-10 text-muted-foreground">
                                {labels.emptyParticipants}
                            </p>
                        )}
                        <div className="border-t px-4 py-3 text-muted-foreground">
                            <p>
                                {labels.shownParticipants
                                    .replace('{from}', number.format(rangeStart))
                                    .replace('{to}', number.format(rangeEnd))
                                    .replace(
                                        '{total}',
                                        number.format(snapshot.pagination.totalItems),
                                    )}
                            </p>
                            <NumberedPagination
                                page={page}
                                totalPages={totalPages}
                                hrefForPage={href}
                                label={labels.participantPagination}
                                previousLabel={labels.previous}
                                nextLabel={labels.next}
                                pageLabel={(value) =>
                                    cabinet.pagePosition
                                        .replace('{page}', number.format(value))
                                        .replace('{pages}', number.format(totalPages))
                                }
                                prefetch={false}
                                onPageChange={(value) => {
                                    globalThis.history.pushState(null, '', href(value))
                                }}
                            />
                        </div>
                    </section>
                )}
            </div>
        </EventsWorkspace>
    )
}

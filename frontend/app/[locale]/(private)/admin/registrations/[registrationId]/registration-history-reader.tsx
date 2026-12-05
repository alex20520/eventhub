'use client'

import type { CancelRegistrationResponse, RegistrationHistoryPage } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zRegistrationHistoryPage } from '@repo/api/schemas'
import { Button, buttonVariants } from '@repo/core/button'
import { NumberedPagination } from '@repo/core/pagination'
import { TypographyPreset } from '@repo/core/typography'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import Link from 'next/link'
import { useEffect, useRef, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import {
    acceptManagementCancellation,
    cancelledRegistration,
} from '#/modules/management/accept-cancellation'
import { denyManagementAccess } from '#/modules/management/deny-access'
import { EventsWorkspace } from '#/modules/management/events-workspace'
import { getHistoryMessages } from '#/modules/management/history-messages'
import { participantHref, registrationCardHref } from '#/modules/management/participant-query'
import { ManagementRegistrationRecord } from '#/modules/management/registration-record'
import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { AdminCancellation } from '@/[locale]/(private)/admin/registrations/[registrationId]/admin-cancellation'
import { observeAdminResult } from '@/[locale]/(private)/admin/registrations/[registrationId]/admin-result-polling'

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
    const client = useQueryClient()
    const session = useParticipantSession()
    const resultRef = useRef<HTMLParagraphElement>(null)
    const [accepted, setAccepted] = useState<{
        ownerUserId: string
        result: CancelRegistrationResponse
    } | null>(null)
    const { cabinet, management: labels } = getMessages(locale)
    const text = getHistoryMessages(locale)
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
        refetchOnWindowFocus: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        queryFn: async ({ signal }) => {
            const search = new URLSearchParams({ locale, page: String(page) })
            const response = await participantGet(
                session,
                `/api/participant/management-registrations/${encodeURIComponent(registrationId)}/history?${search}`,
                { signal },
            )

            if (response?.status === 403) {
                denyManagementAccess(client, session.ownerUserId, 'admin')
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
    const owner = session.ownerUserId
    useEffect(
        () =>
            observeAdminResult(
                client,
                participantKeys.registrationHistory(owner, locale, registrationId, page),
                document,
                globalThis,
            ),
        [client, owner, locale, registrationId, page],
    )
    let snapshot = typeof query.data === 'object' ? query.data : undefined
    const acceptedResult =
        accepted?.ownerUserId === session.ownerUserId &&
        accepted.result.cancellation.registrationId === registrationId
            ? accepted.result
            : null

    useEffect(() => {
        if (acceptedResult) {
            resultRef.current?.focus({ preventScroll: true })
        }
    }, [acceptedResult])

    // Принятое решение команды показываем сразу, пока GET ещё не вернул отменённое место.
    if (snapshot && acceptedResult && snapshot.registration.status !== 'cancelled') {
        snapshot = {
            ...snapshot,
            registration: cancelledRegistration(snapshot.registration, acceptedResult),
        }
    }

    const backHref = snapshot
        ? participantHref('admin', locale, snapshot.registration.eventId, listPage, status)
        : undefined
    const pagination = snapshot?.pagination
    const lastPage = pagination
        ? Math.max(1, Math.ceil(pagination.totalItems / pagination.pageSize))
        : 1
    const empty = snapshot?.timeline.length === 0
    const from = pagination && !empty ? (pagination.page - 1) * pagination.pageSize + 1 : 0
    const to = snapshot && !empty ? from + snapshot.timeline.length - 1 : 0
    const showHistoryNavigation =
        (empty && page > 1) || (page !== lastPage && (pagination?.totalItems ?? 0) > 0)
    const number = new Intl.NumberFormat(locale)
    const hrefForPage = (nextPage: number) =>
        registrationCardHref(locale, registrationId, listPage, status, nextPage)
    return (
        <EventsWorkspace
            locale={locale}
            scope="admin"
            currentPage="registration"
            participantsHref={backHref}
        >
            <TypographyPreset
                as="div"
                preset="body"
                className="grid min-w-0 gap-4 wrap-anywhere"
                aria-busy={query.isFetching}
            >
                {snapshot && acceptedResult && (
                    <p ref={resultRef} tabIndex={-1} role="status" className="sr-only">
                        {getMessages(locale).status.states.bookingCancelled}
                    </p>
                )}
                {!snapshot && (
                    <TypographyPreset as="h1" preset="page-title">
                        {text.title}
                    </TypographyPreset>
                )}
                {query.isPending && <p role="status">{text.loading}</p>}
                {query.isError && (
                    <p role="alert" className={`
                        rounded-sm border border-warning/30 bg-warning-soft p-4 text-warning
                    `}>
                        {snapshot ? text.stale : text.failed}
                    </p>
                )}
                {query.data === 'forbidden' && (
                    <p role="alert" className="rounded-md border bg-card p-6">
                        {labels.forbidden}
                    </p>
                )}
                {query.data === 'missing' && (
                    <p role="alert" className="rounded-md border bg-card p-6">
                        {cabinet.unavailable}
                    </p>
                )}
                {snapshot && backHref !== undefined && (
                    <ManagementRegistrationRecord
                        {...{ locale, snapshot }}
                        action={
                            acceptedResult === null ? (
                                <AdminCancellation
                                    allowed={snapshot.registration.status !== 'cancelled'}
                                    locale={locale}
                                    registrationId={registrationId}
                                    onAccepted={(result) => {
                                        setAccepted({ ownerUserId: session.ownerUserId, result })
                                        void acceptManagementCancellation(
                                            client,
                                            session.ownerUserId,
                                            snapshot.registration.eventId,
                                            result,
                                        )
                                    }}
                                />
                            ) : undefined
                        }
                        historyStartHref={hrefForPage(1)}
                    >
                        <div className="border-t pt-4 text-muted-foreground">
                            <div className="grid gap-3">
                                <p>
                                    {text.order} {snapshot.registration.event.timezone}
                                </p>
                                {empty && <p>{text.empty}</p>}
                                <p role="status">
                                    {text.range
                                        .replace('{from}', number.format(from))
                                        .replace('{to}', number.format(to))
                                        .replace(
                                            '{total}',
                                            number.format(snapshot.pagination.totalItems),
                                        )}
                                </p>
                                {showHistoryNavigation && (
                                    <div className="flex flex-wrap gap-2">
                                        {empty && page > 1 && (
                                            <Link
                                                prefetch={false}
                                                href={hrefForPage(1)}
                                                className={buttonVariants({ variant: 'outline' })}
                                            >
                                                {labels.first}
                                            </Link>
                                        )}
                                        {page !== lastPage &&
                                            snapshot.pagination.totalItems > 0 && (
                                                <Link
                                                    prefetch={false}
                                                    href={hrefForPage(lastPage)}
                                                    className={buttonVariants({
                                                        variant: 'outline',
                                                    })}
                                                >
                                                    {text.latest}
                                                </Link>
                                            )}
                                    </div>
                                )}
                            </div>
                            <NumberedPagination
                                page={page}
                                totalPages={lastPage}
                                hrefForPage={hrefForPage}
                                label={text.pagination}
                                pageLabel={(value) => text.page.replace('{page}', String(value))}
                                previousLabel={labels.previous}
                                nextLabel={labels.next}
                                prefetch={false}
                            />
                        </div>
                    </ManagementRegistrationRecord>
                )}
                {query.isError && (
                    <Button
                        type="button"
                        variant="outline"
                        loading={query.isFetching}
                        className="justify-self-start"
                        onClick={() => {
                            void query.refetch({ cancelRefetch: false })
                        }}
                    >
                        {cabinet.retryRead}
                    </Button>
                )}
            </TypographyPreset>
        </EventsWorkspace>
    )
}

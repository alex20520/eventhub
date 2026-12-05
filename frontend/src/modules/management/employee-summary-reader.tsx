'use client'

import type { Locale } from '#/i18n/messages'

import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useEffect } from 'react'

import { getMessages } from '#/i18n/messages'
import { EmployeeSummary } from '#/modules/management/employee-summary'
import {
    employeeSummaryOptions,
    hideOccupancySummaryLink,
} from '#/modules/management/employee-summary-refresh'
import { ManagementScreenHeader } from '#/modules/management/screen-header'
import { SummaryRefresh } from '#/modules/management/summary-refresh'
import { useParticipantSession } from '#/modules/participant-session/session-context'

export function EmployeeSummaryReader({ eventId, locale }: { eventId: string; locale: Locale }) {
    const session = useParticipantSession()
    const client = useQueryClient()
    const query = useQuery(employeeSummaryOptions(session, eventId, client))
    const labels = getMessages(locale).management
    const snapshot = typeof query.data === 'object' ? query.data : undefined
    useEffect(() => {
        if (typeof query.data === 'string') {
            hideOccupancySummaryLink(client, session.ownerUserId, eventId)
        }
    }, [client, eventId, query.data, session.ownerUserId])
    const refusals = {
        feature_not_available: labels.summaryUnavailable,
        feature_access_denied: labels.summaryForbidden,
        event_not_found: labels.missingEvent,
        unauthorized: getMessages(locale).auth.sessionExpired,
    }
    return (
        <div className="grid min-w-0 gap-6" aria-busy={query.isFetching}>
            <ManagementScreenHeader
                eyebrow={labels.summaryEmployee}
                title={labels.occupancySummary}
                description={labels.summaryDescription}
                actions={
                    <SummaryRefresh
                        locale={locale}
                        pending={query.isFetching}
                        onRefresh={() => {
                            void query.refetch({ cancelRefetch: false })
                        }}
                    />
                }
            />
            {query.isPending && <p role="status">{labels.summaryRefreshing}</p>}
            {query.isError && (
                <p
                    role="alert"
                    className="rounded-md border bg-warning-soft p-4 text-sm text-warning"
                >
                    {snapshot ? labels.summaryStale : labels.summaryFailed}
                </p>
            )}
            {typeof query.data === 'string' && (
                <p role="alert" className="rounded-md border bg-card p-6 text-sm">
                    {refusals[query.data]}
                </p>
            )}
            {snapshot && <EmployeeSummary data={snapshot} locale={locale} />}
        </div>
    )
}

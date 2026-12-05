import type { EmployeeOccupancySummary, ManagementEvents, ManagementParticipants } from '@repo/api'
import type { QueryClient } from '@tanstack/react-query'

import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { zEmployeeOccupancySummary, zErrorResponse } from '@repo/api/schemas'
import { queryOptions } from '@tanstack/react-query'

import { participantGet } from '#/modules/participant-session/participant-get'
import { participantKeys } from '#/modules/participant-session/query-keys'

export type EmployeeSummarySnapshot =
    | 'event_not_found'
    | 'feature_access_denied'
    | 'feature_not_available'
    | 'unauthorized'
    | EmployeeOccupancySummary

export function hideOccupancySummaryLink(client: QueryClient, owner: string, eventId: string) {
    const hide = (event: ManagementParticipants['event']) =>
        event.eventId === eventId
            ? { ...event, features: { ...event.features, occupancySummaryAvailable: false } }
            : event
    const filters = {
        predicate: ({ queryKey }: { queryKey: readonly unknown[] }) =>
            queryKey[0] === 'participant' &&
            queryKey[1] === owner &&
            (queryKey[2] === 'management-events' ||
                (queryKey[2] === 'management-participants' && queryKey[5] === eventId)),
    }
    client.setQueriesData<ManagementEvents | ManagementParticipants | string | null>(
        filters,
        (data) => {
            if (typeof data !== 'object' || data === null) {
                return data
            }
            return 'event' in data
                ? { ...data, event: hide(data.event) }
                : { ...data, items: data.items.map(hide) }
        },
    )
    // Следующее открытие рабочего раздела проверит hint; отказ preview не перечитывает участников.
    void client.invalidateQueries({ ...filters, refetchType: 'none' })
}

export function employeeSummaryOptions(
    session: ParticipantReadSession,
    eventId: string,
    client: QueryClient,
) {
    return queryOptions<EmployeeSummarySnapshot>({
        queryKey: participantKeys.employeeSummary(session.ownerUserId, eventId),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnMount: (query) => query.state.isInvalidated,
        refetchOnReconnect: false,
        refetchOnWindowFocus: true,
        queryFn: async ({ signal }) => {
            const response = await participantGet(
                session,
                `/api/participant/management-events/${encodeURIComponent(eventId)}/occupancy-summary`,
                { signal },
            )
            signal.throwIfAborted()

            if (response === null || response.status === 401) {
                hideOccupancySummaryLink(client, session.ownerUserId, eventId)
                return 'unauthorized'
            }

            if (response.status === 403) {
                hideOccupancySummaryLink(client, session.ownerUserId, eventId)
                return 'feature_access_denied'
            }

            if (response.status === 404) {
                const error = zErrorResponse
                    .extend({
                        error: zErrorResponse.shape.error.pick({ code: true }),
                    })
                    .safeParse(await response.json())
                signal.throwIfAborted()
                const code = error.success ? error.data.error.code : undefined

                if (code === 'feature_not_available' || code === 'event_not_found') {
                    hideOccupancySummaryLink(client, session.ownerUserId, eventId)
                    return code === 'event_not_found' ? 'event_not_found' : 'feature_not_available'
                }
            }

            if (response.status !== 200) {
                throw new Error('employee_summary_failed')
            }

            const data = zEmployeeOccupancySummary.parse(await response.json())
            signal.throwIfAborted()

            if (data.eventId !== eventId) {
                throw new Error('employee_summary_event_mismatch')
            }
            return data
        },
    })
}

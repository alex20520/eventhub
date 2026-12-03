'use client'

import type { MyRegistrationGroupResponse, MyRegistrationResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import {
    zErrorResponse,
    zMyRegistrationGroupResponse,
    zMyRegistrationResponse,
} from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'
import { useCabinetActionBoundary } from '@/[locale]/(private)/cabinet/_components/use-cabinet-action-boundary'

type DetailData = MyRegistrationGroupResponse | MyRegistrationResponse

type DetailProps = (
    | { initialData?: MyRegistrationGroupResponse; kind: 'group' }
    | { initialData?: MyRegistrationResponse; kind: 'place' }
) & {
    locale: Locale
    resourceId: string
}

export function CabinetDetailReader(props: DetailProps) {
    const session = useParticipantSession()

    return (
        <CabinetDetailReading
            key={`${session.ownerUserId}:${props.locale}:${props.kind}:${props.resourceId}`}
            {...props}
        />
    )
}

function CabinetDetailReading({ initialData, kind, locale, resourceId }: DetailProps) {
    const labels = getMessages(locale).cabinet
    const { ownerUserId, runProtected } = useParticipantSession()
    const [client] = useState(() => new QueryClient())
    const detailLabels = kind === 'place' ? labels.place : labels.groupDetails
    const collection = kind === 'place' ? 'registrations' : 'registration-groups'
    const missingCode = kind === 'place' ? 'registration_not_found' : 'registration_group_not_found'
    const query = useQuery<DetailData | null>(
        {
            queryKey: ['cabinet-detail', ownerUserId, kind, locale, resourceId],
            initialData,
            initialDataUpdatedAt: 0,
            enabled: false,
            retry: false,
            gcTime: 0,
            queryFn: async ({ signal }) => {
                const search = new URLSearchParams({ locale })
                const response = await runProtected(ownerUserId, async () =>
                    fetch(
                        `/api/participant/${collection}/${encodeURIComponent(resourceId)}?${search}`,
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

                    if (error.success && error.data.error.code === missingCode) {
                        return null
                    }
                }

                if (response?.status !== 200) {
                    throw new Error('cabinet_detail_read_failed')
                }

                return parseDetail(await response.json(), kind, resourceId)
            },
        },
        client,
    )

    useEffect(() => () => client.clear(), [client])

    const { data } = query
    const seats = detailSeats(data)

    function refreshDetail() {
        query.refetch().catch(() => undefined)
    }

    useCabinetActionBoundary(seats, refreshDetail)
    const hasData = data !== undefined && data !== null
    const failed = query.isError || query.data === undefined
    const announcement =
        query.dataUpdatedAt > 0 && !query.isError && !query.isFetching ? detailLabels.updated : ''

    return (
        <div className="grid gap-6" aria-busy={query.isFetching}>
            {failed ? <p role="alert">{hasData ? labels.refreshFailed : labels.failed}</p> : null}
            {query.data === null ? <p role="status">{labels.unavailable}</p> : null}
            {hasData ? (
                'registration' in data ? (
                    <CabinetPlace
                        item={data.registration}
                        locale={locale}
                        onAccepted={refreshDetail}
                    />
                ) : (
                    <CabinetGroup group={data.group} locale={locale} onAccepted={refreshDetail} />
                )
            ) : null}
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
                {query.isFetching ? detailLabels.refreshing : detailLabels.refresh}
            </Button>
        </div>
    )
}

function parseDetail(body: unknown, kind: DetailProps['kind'], resourceId: string): DetailData {
    const data =
        kind === 'place'
            ? zMyRegistrationResponse.parse(body)
            : zMyRegistrationGroupResponse.parse(body)
    const id = 'registration' in data ? data.registration.registrationId : data.group.groupId

    if (id !== resourceId) {
        throw new Error('cabinet_detail_read_failed')
    }

    return data
}

function detailSeats(data: DetailData | null | undefined) {
    if (data === undefined || data === null) {
        return []
    }

    return 'registration' in data ? [data.registration] : data.group.seats
}

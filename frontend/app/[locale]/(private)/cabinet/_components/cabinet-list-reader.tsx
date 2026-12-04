'use client'

import type { Locale } from '#/i18n/messages'
import type { CabinetEvents, CabinetPeriod } from '#/modules/cabinet/list'

import { Button } from '@repo/core/button'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { readCabinetEvents } from '#/modules/cabinet/read-cabinet-events'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'

export function CabinetListReader({
    locale,
    page,
    period,
}: {
    locale: Locale
    page: number
    period: CabinetPeriod
}) {
    const session = useParticipantSession()

    return (
        <CabinetListReading
            key={`${session.ownerUserId}:${locale}:${period}:${page}`}
            locale={locale}
            page={page}
            period={period}
        />
    )
}

function CabinetListReading({ locale, page, period }: Parameters<typeof CabinetListReader>[0]) {
    const labels = getMessages(locale).cabinet
    const session = useParticipantSession()
    const { ownerUserId } = session
    // Персональная выдача живёт только в проверенном дереве текущей сессии.
    const query = useQuery<CabinetEvents>({
        queryKey: participantKeys.list(ownerUserId, locale, period, page),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        refetchOnReconnect: false,
        queryFn: async ({ signal }) => readCabinetEvents(session, { locale, period, page, signal }),
    })

    const [acceptedSnapshot, setAcceptedSnapshot] = useState<number | null>(null)
    const hasData = query.data !== undefined
    const failed = query.isError || !hasData
    const errorLabel = hasData ? labels.refreshFailed : labels.failed

    const refreshLabel = failed ? labels.retryRead : labels.groupDetails.refresh

    return (
        <div className="grid gap-6" aria-busy={query.isFetching}>
            {failed ? (
                <p role="alert">
                    {acceptedSnapshot === query.dataUpdatedAt &&
                        `${labels.cancellationResult.accepted} `}
                    {errorLabel}
                </p>
            ) : null}
            {query.data !== undefined ? (
                <CabinetList
                    data={query.data}
                    locale={locale}
                    period={period}
                    onAccepted={() => {
                        setAcceptedSnapshot(query.dataUpdatedAt)
                        query.refetch().catch(() => undefined)
                    }}
                />
            ) : null}
            {(failed || (query.data?.items.length ?? 0) > 0) && (
                <Button
                    type="button"
                    variant="outline"
                    className="justify-self-start"
                    loading={query.isFetching}
                    onClick={() => {
                        void query.refetch({ cancelRefetch: false })
                    }}
                >
                    {query.isFetching ? labels.refreshing : refreshLabel}
                </Button>
            )}
        </div>
    )
}

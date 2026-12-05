'use client'

import type { Locale } from '#/i18n/messages'
import type { CabinetEvents, CabinetPeriod } from '#/modules/cabinet/list'

import { Button } from '@repo/core/button'
import { typographyPresetVariants } from '@repo/core/typography'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { readCabinetEvents } from '#/modules/cabinet/read-cabinet-events'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'

function hasPendingPayment(data: CabinetEvents | undefined) {
    return data?.items.some(
        (item) =>
            item.status === 'pending_payment' ||
            data.groups[item.groupId]?.some((seat) => seat.status === 'pending_payment'),
    ) === true
}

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
        refetchOnMount: ({ state }) => state.isInvalidated || hasPendingPayment(state.data),
        refetchInterval: ({ state }) =>
            state.status !== 'error' && hasPendingPayment(state.data) ? 5_000 : false,
        refetchOnReconnect: false,
        queryFn: async ({ signal }) => readCabinetEvents(session, { locale, period, page, signal }),
    })

    const [acceptedSnapshot, setAcceptedSnapshot] = useState<number | null>(null)
    const hasData = query.data !== undefined
    const failed = query.isError || query.errorUpdatedAt > query.dataUpdatedAt
    const errorLabel = hasData ? labels.refreshFailed : labels.failed

    return (
        <div
            className={typographyPresetVariants({
                preset: 'body',
                className: 'grid min-w-0 gap-6 wrap-anywhere',
            })}
            aria-busy={query.isFetching}
        >
            {query.isPending && !failed ? <p role="status">{labels.loading}</p> : null}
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
            {failed && (
                <Button
                    type="button"
                    variant="outline"
                    className="justify-self-start"
                    loading={query.isFetching}
                    onClick={() => {
                        void query.refetch({ cancelRefetch: false })
                    }}
                >
                    {query.isFetching ? labels.refreshing : labels.retryRead}
                </Button>
            )}
        </div>
    )
}

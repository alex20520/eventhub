'use client'

import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zMyRegistrationsResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'

export function CabinetListReader({
    initialData,
    locale,
    page,
    period,
}: {
    initialData?: MyRegistrationsResponse
    locale: Locale
    page: number
    period: 'current' | 'past'
}) {
    const session = useParticipantSession()

    return (
        <CabinetListReading
            key={`${session.ownerUserId}:${locale}:${period}:${page}`}
            initialData={initialData}
            locale={locale}
            page={page}
            period={period}
        />
    )
}

function CabinetListReading({
    initialData,
    locale,
    page,
    period,
}: Parameters<typeof CabinetListReader>[0]) {
    const labels = getMessages(locale).cabinet
    const { ownerUserId, runProtected } = useParticipantSession()
    // Персональная выдача живёт только в проверенном дереве текущей сессии.
    const [client] = useState(() => new QueryClient())
    const query = useQuery(
        {
            queryKey: ['cabinet-list', ownerUserId, locale, period, page],
            initialData,
            initialDataUpdatedAt: 0,
            enabled: false,
            retry: false,
            gcTime: 0,
            queryFn: async ({ signal }) => {
                const search = new URLSearchParams({ locale, period, page: String(page) })
                const response = await runProtected(ownerUserId, async () =>
                    fetch(`/api/participant/registrations?${search}`, {
                        method: 'GET',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'x-participant-owner-id': ownerUserId },
                        signal,
                    }),
                )

                if (response?.status !== 200) {
                    throw new Error('cabinet_list_read_failed')
                }

                return zMyRegistrationsResponse.parse(await response.json())
            },
        },
        client,
    )

    useEffect(() => () => client.clear(), [client])

    const hasData = query.data !== undefined
    const failed = query.isError || !hasData
    const errorLabel = hasData ? labels.refreshFailed : labels.failed

    return (
        <div className="grid gap-6" aria-busy={query.isFetching}>
            {failed ? <p role="alert">{errorLabel}</p> : null}
            {query.data !== undefined ? (
                <CabinetList data={query.data} locale={locale} period={period} />
            ) : null}
            {failed && (
                <Button
                    type="button"
                    variant="outline"
                    className="justify-self-start"
                    loading={query.isFetching}
                    onClick={() => {
                        query.refetch().catch(() => undefined)
                    }}
                >
                    {query.isFetching ? labels.refreshing : labels.retryRead}
                </Button>
            )}
        </div>
    )
}

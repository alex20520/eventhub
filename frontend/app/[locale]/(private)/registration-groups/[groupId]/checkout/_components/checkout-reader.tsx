'use client'

import type { Locale } from '#/i18n/messages'
import type { CheckoutSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'

import { zGroupPaymentStatusResponse, zMyRegistrationGroupResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useEffect, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { Checkout } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'

export function CheckoutReader({ groupId, locale }: { groupId: string; locale: Locale }) {
    const { ownerUserId } = useParticipantSession()

    return (
        <CheckoutReading
            key={`${ownerUserId}:${groupId}:${locale}`}
            groupId={groupId}
            locale={locale}
        />
    )
}

function CheckoutReading({ groupId, locale }: { groupId: string; locale: Locale }) {
    const labels = getMessages(locale).checkout
    const { ownerUserId, runProtected } = useParticipantSession()
    const [client] = useState(() => new QueryClient())
    const query = useQuery<CheckoutSnapshot | null>(
        {
            queryKey: ['checkout', ownerUserId, groupId, locale],
            retry: false,
            networkMode: 'always',
            gcTime: 0,
            refetchOnWindowFocus: false,
            queryFn: async ({ signal }) => {
                const path = `/api/participant/registration-groups/${encodeURIComponent(groupId)}`
                const [groupResponse, statusResponse] = await Promise.all(
                    [`${path}?${new URLSearchParams({ locale })}`, `${path}/payment-status`].map(
                        async (url) =>
                            runProtected(ownerUserId, async () =>
                                fetch(url, {
                                    method: 'GET',
                                    credentials: 'same-origin',
                                    cache: 'no-store',
                                    headers: { 'X-Participant-Owner-Id': ownerUserId },
                                    signal,
                                }),
                            ),
                    ),
                )

                if (groupResponse?.status === 404 || statusResponse?.status === 404) {
                    return null
                }

                if (groupResponse?.status !== 200 || statusResponse?.status !== 200) {
                    throw new Error('checkout_read_failed')
                }

                const { group } = zMyRegistrationGroupResponse.parse(await groupResponse.json())
                const snapshot = zGroupPaymentStatusResponse.parse(await statusResponse.json())

                if (
                    group.groupId !== groupId ||
                    snapshot.groupId !== groupId ||
                    group.eventId !== snapshot.eventId
                ) {
                    throw new Error('checkout_resource_mismatch')
                }

                const participants = new Map(
                    group.seats.map((seat) => [seat.registrationId, seat.participant]),
                )
                const seats = snapshot.seats.map((seat) => {
                    const participant = participants.get(seat.registrationId)

                    if (participant === undefined) {
                        throw new Error('checkout_participant_missing')
                    }

                    return { ...seat, participant }
                })

                return { ...snapshot, seats }
            },
        },
        client,
    )

    useEffect(() => () => client.clear(), [client])

    const snapshot = query.isSuccess && !query.isFetching ? query.data : undefined

    return (
        <div className="grid min-w-0 gap-4" aria-busy={query.isFetching}>
            {query.isFetching ? <p role="status">{labels.loading}</p> : null}
            {query.isError ? <p role="alert">{labels.failed}</p> : null}
            {snapshot === null ? <p role="status">{labels.unavailable}</p> : null}
            {snapshot ? <Checkout snapshot={snapshot} locale={locale} /> : null}
            {query.isError ? (
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => {
                        void query.refetch()
                    }}
                >
                    {labels.retry}
                </Button>
            ) : null}
        </div>
    )
}

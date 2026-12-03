'use client'

import type { GroupPaymentStatusResponse } from '@repo/api'

import type { Messages } from '#/i18n/messages'

import { zGroupPaymentStatusResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import Link from 'next/link'
import { useState } from 'react'

import { useParticipantSession } from '#/modules/participant-session/session-context'

export function RegistrationCurrentState({
    eventId,
    groupId,
    labels,
    locale,
    onStartNew,
    storageUnavailable,
}: {
    eventId: string
    groupId: string
    labels: Messages['registration']
    locale: 'en' | 'ru'
    storageUnavailable: boolean
    onStartNew: () => void
}) {
    const { ownerUserId, runProtected } = useParticipantSession()
    const [client] = useState(() => new QueryClient())
    const query = useQuery<GroupPaymentStatusResponse>(
        {
            queryKey: ['registration-current-state', ownerUserId, groupId],
            retry: false,
            networkMode: 'always',
            gcTime: 0,
            refetchOnWindowFocus: false,
            queryFn: async () => {
                const response = await runProtected(ownerUserId, async () =>
                    fetch(
                        `/api/participant/registration-groups/${encodeURIComponent(groupId)}/payment-status`,
                        {
                            method: 'GET',
                            credentials: 'same-origin',
                            cache: 'no-store',
                            headers: { 'X-Participant-Owner-Id': ownerUserId },
                        },
                    ),
                )

                if (response?.status !== 200) {
                    throw new Error('registration_status_unavailable')
                }

                const data = zGroupPaymentStatusResponse.parse(await response.json())

                if (data.groupId !== groupId || data.eventId !== eventId) {
                    throw new Error('registration_status_mismatch')
                }

                return data
            },
        },
        client,
    )
    const current = query.isSuccess && !query.isFetching ? query.data : null
    const statuses = {
        confirmed: labels.confirmed,
        pending_payment: labels.pendingPayment,
        expired: labels.reservationExpired,
        cancelled: labels.cancelled,
    }

    return (
        <section
            aria-label={labels.currentStateTitle}
            aria-busy={query.isFetching}
            className="grid gap-3"
            role="status"
        >
            <h2 className="font-display text-xl">{labels.currentStateTitle}</h2>
            <p>{labels.recoveryAccepted}</p>
            <p>
                {labels.groupId}: <code>{groupId}</code>
            </p>
            {query.isFetching ? <p>{labels.readingCurrentState}</p> : null}
            {query.isError ? <p role="alert">{labels.currentStateUnavailable}</p> : null}
            {current !== null ? (
                <ul className="grid gap-2">
                    {current.seats.map((seat) => (
                        <li key={seat.registrationId}>
                            {labels.seatId}: <code>{seat.registrationId}</code> ·{' '}
                            {labels.seatStatus}: <span>{statuses[seat.effectiveStatus]}</span>
                        </li>
                    ))}
                </ul>
            ) : null}
            {storageUnavailable ? <p role="alert">{labels.acceptedStorageUnavailable}</p> : null}
            <Link
                className="w-fit text-primary underline"
                href={`/${locale}/cabinet/registration-groups/${encodeURIComponent(groupId)}`}
                prefetch={false}
            >
                {labels.openApplication}
            </Link>
            {query.isError ? (
                <Button
                    type="button"
                    variant="outline"
                    disabled={query.isFetching}
                    onClick={() => {
                        query.refetch().catch(() => undefined)
                    }}
                >
                    {labels.refreshCurrentState}
                </Button>
            ) : null}
            {current !== null ? (
                <Button type="button" variant="outline" onClick={onStartNew}>
                    {labels.startNewRegistration}
                </Button>
            ) : null}
        </section>
    )
}

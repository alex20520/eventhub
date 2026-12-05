'use client'

import type { GroupPaymentStatusResponse } from '@repo/api'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { TypographyPreset } from '@repo/core/typography'
import { useQuery } from '@tanstack/react-query'
import Link from 'next/link'
import { useEffect, useEffectEvent } from 'react'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { readRegistrationStatus } from '#/modules/registration/read-registration-status'
import { seatStates } from '#/modules/registration/registration-status'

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
    const session = useParticipantSession()
    const { ownerUserId } = session
    const query = useQuery<GroupPaymentStatusResponse>({
        queryKey: participantKeys.paymentStatus(ownerUserId, eventId, groupId),
        retry: false,
        networkMode: 'always',
        gcTime: 0,
        refetchOnWindowFocus: false,
        queryFn: async () => readRegistrationStatus(session, { eventId, groupId }),
    })
    const current = query.data ?? null
    const startNew = useEffectEvent(onStartNew)
    const released =
        current !== null &&
        current.seats.length > 0 &&
        current.seats.every(
            (seat) => seat.effectiveStatus === 'expired' || seat.effectiveStatus === 'cancelled',
        )
    useEffect(() => {
        if (released) {
            startNew()
        }
    }, [released])

    if (released) {
        return null
    }

    return (
        <TypographyPreset
            as="section"
            preset="body"
            aria-label={labels.currentStateTitle}
            aria-busy={query.isFetching}
            className="grid min-w-0 gap-3 wrap-anywhere"
            role="status"
        >
            <TypographyPreset as="h2" preset="section-title">
                {labels.currentStateTitle}
            </TypographyPreset>
            <p>{labels.recoveryAccepted}</p>
            <p>
                {labels.groupId}:{' '}
                <TypographyPreset as="code" preset="technical-value">
                    {groupId}
                </TypographyPreset>
            </p>
            {query.isFetching && current === null ? <p>{labels.readingCurrentState}</p> : null}
            {query.isError ? <p role="alert">{labels.currentStateUnavailable}</p> : null}
            {current !== null ? (
                <ul className="grid gap-2">
                    {current.seats.map((seat) => (
                        <li key={seat.registrationId}>
                            {labels.seatId}:{' '}
                            <TypographyPreset as="code" preset="technical-value">
                                {seat.registrationId}
                            </TypographyPreset>{' '}
                            ·{' '}
                            <PlaceStatus state={seatStates[seat.effectiveStatus]} locale={locale} />
                        </li>
                    ))}
                </ul>
            ) : null}
            {storageUnavailable ? <p role="alert">{labels.acceptedStorageUnavailable}</p> : null}
            <Link
                className="w-fit text-primary underline"
                href={`/${locale}/cabinet/event-registrations/${encodeURIComponent(groupId)}`}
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
        </TypographyPreset>
    )
}

'use client'

import type { Locale } from '#/i18n/messages'
import type { EventBookingSnapshot } from '#/modules/events/booking-availability'
import type { OwnBooking } from '@/[locale]/(public)/events/[id]/_components/booking-panel'

import { useQuery } from '@tanstack/react-query'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'

import { localizedPath } from '#/i18n/paths'
import { readEventBooking } from '#/modules/events/read-event-booking'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'

export function useOwnEventBooking(eventId: string, locale: Locale) {
    const { readSession, state } = useParticipantSessionController()
    const owner = state.status === 'authenticated' ? state.ownerUserId : null
    const blocked = state.status === 'signedOut' || state.status === 'revokeUnconfirmed'
    const ready = state.status !== 'loading'
    const query = useQuery<EventBookingSnapshot>({
        queryKey: participantKeys.booking(owner, locale, eventId),
        enabled: ready,
        retry: false,
        gcTime: 0,
        staleTime: Infinity,
        refetchOnWindowFocus: 'always',
        refetchOnMount: (resource) => resource.state.isInvalidated,
        queryFn: async ({ signal }) => {
            const snapshot = await readEventBooking(eventId, locale, owner, signal)

            if (
                !signal.aborted &&
                !blocked &&
                (snapshot.own.status === 'changed' || state.status === 'unavailable')
            ) {
                await readSession()
            }
            return snapshot
        },
    })
    const { data, refetch } = query
    const displayed = useRef(false)
    const [restoring, setRestoring] = useState(false)
    useLayoutEffect(
        () => () => {
            // Activity сохраняет кеш и компоненты. Старая личная ссылка скрывается до перепроверки.
            if (displayed.current) {
                setRestoring(true)
            }
        },
        [],
    )
    useEffect(() => {
        if (ready && data) {
            displayed.current = true
        }

        if (!restoring || !ready) {
            return
        }

        let current = true
        void refetch({ cancelRefetch: false }).finally(() => {
            if (current) {
                setRestoring(false)
            }
        })

        return () => {
            current = false
        }
    }, [data, ready, refetch, restoring])

    const remaining = data?.own.remainingMs
    useEffect(() => {
        if (remaining == null || !ready) {
            return
        }

        const deadline = performance.now() + remaining
        let timer: ReturnType<typeof setTimeout>

        function schedule() {
            const delay = deadline - performance.now()

            if (delay <= 0) {
                void refetch({ cancelRefetch: false })
            } else {
                timer = setTimeout(schedule, Math.min(delay, 2_147_483_647))
            }
        }

        timer = setTimeout(schedule, remaining > 0 ? Math.min(remaining, 2_147_483_647) : 5000)
        return () => clearTimeout(timer)
    }, [remaining, query.dataUpdatedAt, ready, refetch])

    const result = (ownBooking: OwnBooking) => ({
        ownBooking,
        availability:
            query.isFetching || query.isError || restoring || !ready
                ? null
                : (data?.availability ?? null),
    })

    if (!ready || restoring || query.isFetching) {
        return result({ status: 'loading' })
    }

    if (
        query.isError ||
        !data?.availability ||
        state.status === 'unavailable' ||
        (!blocked && (data.own.status !== 'ready' || data.own.owner !== owner))
    ) {
        return result({
            status: 'error',
            retry: () => {
                void refetch()
            },
        })
    }

    const registration = blocked ? null : data.own.registration

    if (!registration) {
        return result({ status: 'none' })
    }
    return result({
        status: registration.status,
        href: localizedPath(
            `/cabinet/event-registrations/${encodeURIComponent(registration.groupId)}`,
            locale,
        ),
    })
}

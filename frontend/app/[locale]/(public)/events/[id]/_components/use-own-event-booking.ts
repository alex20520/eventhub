'use client'

import type { MyActiveEventRegistrationResponse } from '@repo/api'

import type { BookingAvailabilityResponse } from '#/modules/events/booking-availability'
import type { OwnBooking } from '@/[locale]/(public)/events/[id]/_components/booking-panel'

import { zMyActiveEventRegistrationResponse } from '@repo/api/schemas'
import { useCallback, useEffect, useLayoutEffect, useState } from 'react'

import { localizedPath } from '#/i18n/paths'
import { bookingAvailabilityResponseSchema } from '#/modules/events/booking-availability'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'

interface Snapshot {
    availability: BookingAvailabilityResponse | null
    expiresAt: number | null
    failed: boolean
    key: string
    registration: MyActiveEventRegistrationResponse['registration']
}

export function useOwnEventBooking(eventId: string, locale: 'en' | 'ru') {
    const { readSession, state } = useParticipantSessionController()
    const [revision, setRevision] = useState(0)
    const [snapshot, setSnapshot] = useState<Snapshot | null>(null)
    const owner = state.status === 'authenticated' ? state.ownerUserId : null
    const generation = state.status === 'authenticated' ? state.generation : 0
    const key = `${eventId}:${owner ?? 'guest'}:${generation}:${revision}`
    const retry = useCallback(() => setRevision((value) => value + 1), [])

    useLayoutEffect(() => {
        // Activity сохраняет состояние, но повторяет layout-эффекты до показа страницы.
        // oxlint-disable-next-line react/set-state-in-effect -- Скрываем сохранённый снимок до показа Activity.
        setRevision((value) => value + 1)
        return () => setSnapshot(null)
    }, [])

    useEffect(() => {
        const refreshVisible = () => {
            if (document.visibilityState === 'visible') {
                retry()
            }
        }

        globalThis.addEventListener('focus', refreshVisible)
        document.addEventListener('visibilitychange', refreshVisible)

        return () => {
            globalThis.removeEventListener('focus', refreshVisible)
            document.removeEventListener('visibilitychange', refreshVisible)
        }
    }, [retry])

    const sessionReady = state.status !== 'loading'
    useEffect(() => {
        if (!sessionReady) {
            return
        }

        const controller = new AbortController()
        let current = true

        async function read() {
            try {
                const publicResponse = fetch(
                    `/api/events/${encodeURIComponent(eventId)}/availability?locale=${locale}`,
                    { cache: 'no-store', signal: controller.signal },
                ).then(async (response) => {
                    if (response.status !== 200) {
                        throw new Error('availability_unavailable')
                    }
                    return bookingAvailabilityResponseSchema.parse(await response.json())
                })

                const readRegistration = async () => {
                    // Проверки относятся к текущему показу страницы, включая Back.
                    const verified = await readSession()

                    if (!current || verified !== owner) {
                        throw new Error('owner_changed')
                    }

                    if (owner === null) {
                        return { registration: null, expiresAt: null }
                    }

                    const response = await fetch(
                        `/api/participant/events/${encodeURIComponent(eventId)}/registration`,
                        {
                            cache: 'no-store',
                            credentials: 'same-origin',
                            headers: { 'x-participant-owner-id': owner },
                            signal: controller.signal,
                        },
                    )
                    const receivedAt = performance.now()
                    const serverTime = Date.parse(response.headers.get('date') ?? '')

                    if (response.status !== 200) {
                        throw new Error('own_registration_unavailable')
                    }

                    const data = zMyActiveEventRegistrationResponse.parse(await response.json())
                    let expiresAt: number | null = null

                    if (data.registration?.status === 'pending_payment') {
                        if (!Number.isFinite(serverTime)) {
                            throw new TypeError('server_time_unavailable')
                        }

                        expiresAt =
                            receivedAt +
                            Math.max(0, Date.parse(data.registration.holdExpiresAt) - serverTime)
                    }
                    return { registration: data.registration, expiresAt }
                }

                const [availability, own] = await Promise.all([
                    publicResponse,
                    readRegistration()
                        .then((data) => ({ ...data, failed: false }))
                        .catch(() => ({ registration: null, expiresAt: null, failed: true })),
                ])
                const currentOwner = await readSession()

                if (current && currentOwner === owner) {
                    setSnapshot({ key, ...own, availability })
                }
            } catch {
                if (current) {
                    setSnapshot({
                        key,
                        registration: null,
                        availability: null,
                        expiresAt: null,
                        failed: true,
                    })
                }
            }
        }

        void read()

        return () => {
            current = false
            controller.abort()
        }
    }, [eventId, key, locale, owner, readSession, sessionReady])

    useEffect(() => {
        if (snapshot?.key !== key || snapshot.expiresAt === null) {
            return
        }

        const deadline = snapshot.expiresAt
        let timer: ReturnType<typeof setTimeout>

        const schedule = () => {
            const remaining = deadline - performance.now()

            if (remaining <= 0) {
                retry()
            } else {
                timer = setTimeout(schedule, Math.min(remaining, 2_147_483_647))
            }
        }

        // Просроченный ответ не создаёт непрерывный цикл повторных запросов.
        const remaining = deadline - performance.now()
        timer = setTimeout(schedule, remaining > 0 ? Math.min(remaining, 2_147_483_647) : 5000)
        return () => clearTimeout(timer)
    }, [key, retry, snapshot])

    const result = (ownBooking: OwnBooking) => ({
        ownBooking,
        availability: snapshot?.key === key ? snapshot.availability : null,
    })

    if (state.status === 'unavailable') {
        return result({ status: 'error', retry })
    }

    if (state.status === 'loading' || snapshot?.key !== key) {
        return result({ status: 'loading' })
    }

    if (snapshot.failed) {
        return result({ status: 'error', retry })
    }

    const { registration } = snapshot

    if (registration === null) {
        return result({ status: 'none' })
    }
    return result({
        status: registration.status,
        href: localizedPath(
            `/cabinet/registrations/${encodeURIComponent(registration.registrationId)}`,
            locale,
        ),
    })
}

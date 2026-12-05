'use client'

import type { MyRegistrationGroupSeat } from '@repo/api'

import { useEffect, useEffectEvent, useRef } from 'react'

export function useCabinetActionBoundary(seats: MyRegistrationGroupSeat[], refresh: () => void) {
    const read = useEffectEvent(refresh)
    const checked = useRef(new Set<number>())
    const boundaries = [
        ...new Set(
            seats
                .flatMap((seat) => [
                    // Отмена доступна включительно до cutoffAt.
                    seat.actions.cancel.allowed
                        ? Date.parse(seat.actions.cancel.cutoffAt) + 1
                        : NaN,
                    seat.actions.pay?.allowed
                        ? Date.parse(seat.actions.pay.holdExpiresAt ?? '')
                        : NaN,
                    seat.status === 'pending_payment' ? Date.parse(seat.holdExpiresAt ?? '') : NaN,
                ])
                .filter((value) => Number.isFinite(value)),
        ),
    ]
        .sort((left, right) => left - right)
        .join(',')

    useEffect(() => {
        let timer: ReturnType<typeof setTimeout> | undefined
        const timestamps = boundaries === '' ? [] : boundaries.split(',').map(Number)

        function schedule() {
            const now = Date.now()
            const pending = timestamps.filter((timestamp) => !checked.current.has(timestamp))
            const reached = pending.filter((timestamp) => timestamp <= now)

            if (reached.length > 0) {
                for (const timestamp of reached) {
                    checked.current.add(timestamp)
                }

                read()
            }

            const next = pending.find((timestamp) => timestamp > now)

            if (next !== undefined) {
                // Дальняя дата не должна переполнять 32-битный таймер браузера.
                timer = setTimeout(schedule, Math.min(next - now, 2_147_483_647))
            }
        }

        schedule()

        return () => clearTimeout(timer)
    }, [boundaries])
}

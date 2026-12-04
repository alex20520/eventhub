'use client'

import { useEffect, useEffectEvent, useState } from 'react'

import { checkoutRemainingSeconds } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-deadline'

export function useCheckoutDeadline(holdExpiresAt: string | null, onDeadline: () => void) {
    const [remainingSeconds, setRemainingSeconds] = useState(() =>
        checkoutRemainingSeconds(holdExpiresAt, Date.now()),
    )
    const reached = useEffectEvent(onDeadline)

    useEffect(() => {
        if (holdExpiresAt === null) {
            return
        }

        const deadline = Date.parse(holdExpiresAt)
        let timer: ReturnType<typeof setTimeout>
        let checked = false

        function tick() {
            clearTimeout(timer)
            const now = Date.now()
            const remaining = checkoutRemainingSeconds(holdExpiresAt, now)
            setRemainingSeconds(remaining)

            if (remaining === 0) {
                if (!checked) {
                    checked = true
                    reached()
                }
            } else {
                timer = setTimeout(tick, Math.min(1000, deadline - now))
            }
        }

        const visible = () => {
            if (document.visibilityState === 'visible') {
                tick()
            }
        }

        tick()
        globalThis.addEventListener('focus', tick)
        document.addEventListener('visibilitychange', visible)

        return () => {
            clearTimeout(timer)
            globalThis.removeEventListener('focus', tick)
            document.removeEventListener('visibilitychange', visible)
        }
    }, [holdExpiresAt])

    return remainingSeconds
}

'use client'

import type { Locale } from '#/i18n/messages'

import { useEffect, useState, useSyncExternalStore } from 'react'

import { useParticipantSession } from '#/modules/participant-session/session-context'
import { createCabinetCancellation } from '#/modules/registration/cancellation/recovery'

export function useCabinetCancellation(
    registrationId: string,
    locale: Locale,
    readRecovery?: Parameters<typeof createCabinetCancellation>[0]['readRecovery'],
) {
    const session = useParticipantSession()
    const [operation] = useState(() =>
        createCabinetCancellation({ registrationId, locale, session, readRecovery }),
    )
    const snapshot = useSyncExternalStore(
        operation.subscribe,
        operation.getSnapshot,
        operation.getServerSnapshot,
    )

    useEffect(() => {
        void operation.initialize()
    }, [operation])
    useEffect(() => {
        if (snapshot.retryAt === null || !snapshot.waiting) {
            return
        }

        const timer = setTimeout(
            () => {
                void operation.tick()
            },
            Math.min(2_147_483_647, Math.max(0, snapshot.retryAt - Date.now())),
        )
        return () => clearTimeout(timer)
    }, [operation, snapshot])

    return {
        ...snapshot,
        handleConfirm: operation.handleConfirm,
        refresh: operation.refresh,
        retry: operation.retry,
    }
}

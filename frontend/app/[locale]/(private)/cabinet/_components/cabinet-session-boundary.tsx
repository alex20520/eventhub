'use client'

import type { ComponentProps } from 'react'

import { SessionLoading } from '#/modules/participant-session/session-loading'
import { focusManager } from '@tanstack/react-query'
import { Button } from '@repo/core/button'
import { useRouter } from 'next/navigation'
import { useEffect, useLayoutEffect, useState } from 'react'
import { flushSync } from 'react-dom'

import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'

export function CabinetSessionBoundary({
    snapshotId,
    retryServerReadOnFocus,
    ...props
}: ComponentProps<typeof ParticipantSessionBoundary> & {
    snapshotId: string
    retryServerReadOnFocus?: boolean
}) {
    const router = useRouter()
    const [activation, setActivation] = useState(0)
    const [suspendedSnapshot, setSuspendedSnapshot] = useState<string | null>(null)

    useLayoutEffect(() => {
        // Activity сохраняет state. Новый ключ при возврате запускает проверку владельца до показа карточек.
        return () => setActivation((previous) => previous + 1)
    }, [])

    useLayoutEffect(() => {
        function hide() {
            flushSync(() => setSuspendedSnapshot(snapshotId))
        }
        function show(event: PageTransitionEvent) {
            if (event.persisted) {
                hide()
                router.refresh()
            }
        }
        window.addEventListener('pagehide', hide)
        window.addEventListener('pageshow', show)
        return () => {
            window.removeEventListener('pagehide', hide)
            window.removeEventListener('pageshow', show)
        }
    }, [router, snapshotId])

    useEffect(() => {
        if (!retryServerReadOnFocus) return
        // Серверный экран ошибки можно перечитать, даже когда reader ещё не смонтирован.
        return focusManager.subscribe((visible) => {
            if (visible) router.refresh()
        })
    }, [retryServerReadOnFocus, router])

    if (suspendedSnapshot === snapshotId) {
        return (
            <div className="grid gap-4">
                {props.loadingFallback ?? <SessionLoading label={props.labels.checkingSession} />}
                <Button type="button" variant="outline" onClick={() => router.refresh()}>
                    {props.labels.refreshSession}
                </Button>
            </div>
        )
    }
    return <ParticipantSessionBoundary key={activation} snapshotId={snapshotId} {...props} />
}

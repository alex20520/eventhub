'use client'

import type { ComponentProps } from 'react'

import { Button } from '@repo/core/button'
import { focusManager, useQueryClient } from '@tanstack/react-query'
import { useRouter } from 'next/navigation'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

import { usePageTransition } from '#/hooks/use-page-transition'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { SessionLoading } from '#/modules/participant-session/session-loading'

export function CabinetSessionBoundary({
    recheckAccessOnRestore,
    retryServerReadOnFocus,
    snapshotId,
    ...props
}: ComponentProps<typeof ParticipantSessionBoundary> & {
    recheckAccessOnRestore?: boolean
    retryServerReadOnFocus?: boolean
    snapshotId: string
}) {
    const router = useRouter()
    const client = useQueryClient()
    const ownHistoryMarker = useRef<string | null>(null)
    const [activation, setActivation] = useState(0)
    const [suspendedSnapshot, setSuspendedSnapshot] = useState<string | null>(null)

    useLayoutEffect(() => {
        const location = globalThis.location.href

        // Activity сохраняет state. Новый ключ при возврате запускает проверку владельца до показа карточек.
        return () => {
            if (globalThis.location.href !== location) {
                ownHistoryMarker.current = null
            }

            setActivation((previous) => previous + 1)
        }
    }, [])

    useLayoutEffect(() => {
        if (!recheckAccessOnRestore) {
            return
        }

        // Запись истории переживает как скрытие Activity, так и повторное монтирование страницы.
        const state: unknown = globalThis.history.state
        const entry = typeof state === 'object' && state !== null ? state : {}

        if (
            'managementSnapshotId' in entry &&
            entry.managementSnapshotId === snapshotId &&
            ownHistoryMarker.current !== snapshotId
        ) {
            // HydrationBoundary обновляет существующий query после рендера: старый снимок нельзя переиспользовать.
            client.removeQueries({ queryKey: ['participant'] })
            setSuspendedSnapshot(snapshotId)
            router.refresh()
            return
        }

        // Повторный запуск эффекта в StrictMode не является возвратом через историю.
        ownHistoryMarker.current = snapshotId
        globalThis.history.replaceState({ ...entry, managementSnapshotId: snapshotId }, '')
    }, [client, recheckAccessOnRestore, router, snapshotId])

    function hide() {
        if (recheckAccessOnRestore) {
            client.removeQueries({ queryKey: ['participant'] })
        }

        flushSync(() => setSuspendedSnapshot(snapshotId))
    }

    usePageTransition('pagehide', hide)
    usePageTransition('pageshow', (event) => {
        if (!event.persisted) {
            return
        }

        hide()
        router.refresh()
    })

    useEffect(() => {
        if (!retryServerReadOnFocus) {
            return
        }
        // Серверный экран ошибки можно перечитать, даже когда reader ещё не смонтирован.
        return focusManager.subscribe((visible) => {
            if (visible) {
                router.refresh()
            }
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

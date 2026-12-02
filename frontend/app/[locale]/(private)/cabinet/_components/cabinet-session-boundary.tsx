'use client'

import type { ComponentProps } from 'react'

import { Button } from '@repo/core/button'
import { useRouter } from 'next/navigation'
import { useLayoutEffect, useRef, useState } from 'react'
import { flushSync } from 'react-dom'

import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'

export function CabinetSessionBoundary({
    snapshotId,
    ...props
}: ComponentProps<typeof ParticipantSessionBoundary> & { snapshotId: string }) {
    const router = useRouter()
    const attached = useRef(false)
    const restoredActivity = useRef(false)
    const [suspendedSnapshot, setSuspendedSnapshot] = useState<string | null>(null)

    useLayoutEffect(() => {
        let refreshing = false

        const suspend = () => {
            // Скрываем персональное дерево до снимка bfcache, а не после его показа.
            flushSync(() => setSuspendedSnapshot(snapshotId))
        }

        const restore = () => {
            if (refreshing) {
                return
            }

            refreshing = true
            router.refresh()
        }

        const show = (event: PageTransitionEvent) => {
            if (!event.persisted) {
                return
            }

            suspend()
            restore()
        }

        const focus = () => {
            suspend()
            restore()
        }

        const visibility = () => {
            if (document.visibilityState === 'hidden') {
                suspend()
            } else {
                focus()
            }
        }

        if (restoredActivity.current) {
            restoredActivity.current = false
            // Next Activity сохраняет состояние при навигации назад и повторно запускает effects.
            setSuspendedSnapshot(snapshotId)
            restore()
        }

        attached.current = true
        globalThis.addEventListener('pagehide', suspend)
        globalThis.addEventListener('pageshow', show)
        globalThis.addEventListener('focus', focus)
        document.addEventListener('visibilitychange', visibility)

        return () => {
            attached.current = false
            // StrictMode сразу подключает effects снова; Activity возвращается в другом такте.
            queueMicrotask(() => {
                if (!attached.current) {
                    restoredActivity.current = true
                }
            })
            globalThis.removeEventListener('pagehide', suspend)
            globalThis.removeEventListener('pageshow', show)
            globalThis.removeEventListener('focus', focus)
            document.removeEventListener('visibilitychange', visibility)
        }
    }, [router, snapshotId])

    if (suspendedSnapshot === snapshotId) {
        return (
            <div className="grid gap-4">
                {props.loadingFallback ?? <p role="status">{props.labels.checkingSession}</p>}
                <Button type="button" variant="outline" onClick={() => router.refresh()}>
                    {props.labels.refreshSession}
                </Button>
            </div>
        )
    }
    return <ParticipantSessionBoundary snapshotId={snapshotId} {...props} />
}

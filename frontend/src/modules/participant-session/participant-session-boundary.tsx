'use client'

import type { ReactNode, RefObject } from 'react'

import type { Messages } from '#/i18n/messages'

import { SessionLoading } from '#/modules/participant-session/session-loading'
import { Button } from '@repo/core/button'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useRef } from 'react'

import { AuthFlow } from '#/modules/participant-session/auth/auth-flow'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'

interface ParticipantSessionBoundaryProps {
    authHref?: string
    children?: ReactNode
    expectedOwnerUserId?: string
    labels: Messages['auth']
    loadingFallback?: ReactNode
    reloadAfterVerification?: boolean
    requireVerification?: boolean
    returnPath: string
    showSignOut?: boolean
    snapshotId?: string
}

export function ParticipantSessionBoundary(props: ParticipantSessionBoundaryProps) {
    const refreshedOwners = useRef(new Set<string>())
    // Новые серверные данные другого владельца требуют новой проверки, даже при сохранённом дереве маршрута.
    return (
        <ParticipantSessionContent
            key={props.snapshotId ?? props.expectedOwnerUserId}
            {...props}
            refreshedOwners={refreshedOwners}
        />
    )
}

function ParticipantOwnerMismatch({
    labels,
    ownerUserId,
    refreshedOwners,
}: {
    labels: Messages['auth']
    ownerUserId: string
    refreshedOwners: RefObject<Set<string>>
}) {
    const router = useRouter()

    useEffect(() => {
        if (refreshedOwners.current.has(ownerUserId)) {
            return
        }

        refreshedOwners.current.add(ownerUserId)
        router.refresh()
    }, [ownerUserId, refreshedOwners, router])

    return (
        <div className="grid gap-4">
            <p role="status">{labels.sessionChanged}</p>
            <Button type="button" variant="outline" onClick={() => globalThis.location.reload()}>
                {labels.refreshSession}
            </Button>
        </div>
    )
}

function ParticipantSessionContent({
    authHref,
    children,
    expectedOwnerUserId,
    labels,
    loadingFallback,
    refreshedOwners,
    reloadAfterVerification = false,
    requireVerification = false,
    showSignOut = true,
    returnPath,
}: ParticipantSessionBoundaryProps & { refreshedOwners: RefObject<Set<string>> }): ReactNode {
    const { access, readSession, signOut, state } =
        useParticipantSessionController(requireVerification)

    if (state.status === 'loading') {
        return loadingFallback ?? <SessionLoading label={labels.checkingSession} />
    }

    if (state.status === 'authenticated') {
        if (expectedOwnerUserId !== undefined && expectedOwnerUserId !== state.ownerUserId) {
            return (
                <ParticipantOwnerMismatch
                    labels={labels}
                    ownerUserId={state.ownerUserId}
                    refreshedOwners={refreshedOwners}
                />
            )
        }

        return (
            <ParticipantSessionContext value={access}>
                <div key={`${state.ownerUserId}:${state.generation}`} className="grid gap-4">
                    {children ?? (
                        <>
                            <h1 className="font-display text-3xl">{labels.signedInTitle}</h1>
                            <p role="status">{labels.signedIn}</p>
                            <Link className="text-primary underline" href={returnPath}>
                                {labels.continue}
                            </Link>
                        </>
                    )}
                    {showSignOut ? (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                void signOut()
                            }}
                        >
                            {labels.signOut}
                        </Button>
                    ) : null}
                </div>
            </ParticipantSessionContext>
        )
    }

    const statusLabel = {
        expired: labels.sessionExpired,
        signedOut: labels.signedOut,
        revokeUnconfirmed: labels.revokeUnconfirmed,
        unavailable: labels.sessionUnavailable,
    }[state.status]

    return (
        <div className="grid gap-4">
            <p
                role={
                    state.status === 'revokeUnconfirmed' || state.status === 'unavailable'
                        ? 'alert'
                        : 'status'
                }
            >
                {statusLabel}
            </p>
            {authHref !== undefined ? (
                <Link className="text-primary underline" href={authHref} prefetch={false}>
                    {labels.eyebrow}
                </Link>
            ) : (
                <AuthFlow
                    labels={labels}
                    reloadAfterVerification={reloadAfterVerification}
                    returnPath={returnPath}
                    onAuthenticated={async () => (await readSession(true)) !== null}
                />
            )}
        </div>
    )
}

'use client'

import type { ReactNode, RefObject } from 'react'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { TypographyPreset } from '@repo/core/typography'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { useEffect, useRef } from 'react'

import { AuthCard } from '#/modules/participant-session/auth/auth-card'
import { AuthFlow } from '#/modules/participant-session/auth/auth-flow'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { SessionLoading } from '#/modules/participant-session/session-loading'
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
    snapshotId?: string
}

export function ParticipantSessionBoundary(props: ParticipantSessionBoundaryProps) {
    const refreshedOwners = useRef(new Set<string>())
    // Новые серверные данные другого владельца требуют новой проверки, даже при сохранённом дереве маршрута.
    const content = (
        <ParticipantSessionContent
            key={props.snapshotId ?? props.expectedOwnerUserId}
            {...props}
            refreshedOwners={refreshedOwners}
        />
    )

    return props.children === undefined ? <AuthCard labels={props.labels}>{content}</AuthCard> : content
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
        <TypographyPreset as="div" preset="body" className="grid gap-4 wrap-anywhere">
            <p role="status">{labels.sessionChanged}</p>
            <Button type="button" variant="outline" onClick={() => globalThis.location.reload()}>
                {labels.refreshSession}
            </Button>
        </TypographyPreset>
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
    returnPath,
}: ParticipantSessionBoundaryProps & { refreshedOwners: RefObject<Set<string>> }): ReactNode {
    const { access, readSession, state } = useParticipantSessionController(requireVerification)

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
                <TypographyPreset
                    key={`${state.ownerUserId}:${state.generation}`}
                    as="div"
                    preset="body"
                    className="grid gap-4 wrap-anywhere"
                >
                    {children ?? (
                        <>
                            <TypographyPreset as="h1" preset="page-title">
                                {labels.signedInTitle}
                            </TypographyPreset>
                            <p role="status">{labels.signedIn}</p>
                            <Link className="text-primary underline" href={returnPath}>
                                {labels.continue}
                            </Link>
                        </>
                    )}
                </TypographyPreset>
            </ParticipantSessionContext>
        )
    }

    const statusLabel = {
        expired: labels.sessionExpired,
        signedOut: labels.signedOut,
        revokeUnconfirmed: labels.revokeUnconfirmed,
        unavailable: labels.sessionUnavailable,
    }[state.status]

    const signIn = (
        <TypographyPreset as="div" preset="body" className="grid gap-4 wrap-anywhere">
            <p
                className={state.status === 'signedOut' && authHref === undefined ? 'sr-only' : undefined}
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
        </TypographyPreset>
    )

    if (children === undefined || authHref !== undefined) {
        return signIn
    }

    return (
        <div className="flex justify-center pt-4 sm:pt-10 md:pt-8">
            <AuthCard labels={labels}>{signIn}</AuthCard>
        </div>
    )
}

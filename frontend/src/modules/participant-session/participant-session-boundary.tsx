'use client'

import type { ReactNode } from 'react'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import Link from 'next/link'

import { AuthFlow } from '#/modules/participant-session/auth/auth-flow'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'

/** One cookie-backed boundary for auth and future protected screens. No retries. */
export function ParticipantSessionBoundary({
    children,
    labels,
    returnPath,
}: {
    children?: ReactNode
    labels: Messages['auth']
    returnPath: string
}) {
    const { access, readSession, signOut, state } = useParticipantSessionController()

    if (state.status === 'loading') {
        return <p role="status">{labels.checkingSession}</p>
    }

    if (state.status === 'authenticated') {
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
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            void signOut()
                        }}
                    >
                        {labels.signOut}
                    </Button>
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
            <AuthFlow
                labels={labels}
                returnPath={returnPath}
                onAuthenticated={async () => (await readSession(true)) !== null}
            />
        </div>
    )
}

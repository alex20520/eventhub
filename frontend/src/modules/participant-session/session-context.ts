'use client'

import type { ParticipantActionResult } from '#/modules/participant-session/action-result'

import { createContext, useContext } from 'react'

export interface ParticipantSessionAccess {
    email?: string
    ownerUserId: string
    runAction: <T>(
        owner: string,
        operation: () => Promise<ParticipantActionResult<T>>,
        options?: { waitForIdle: boolean },
    ) => Promise<ParticipantActionResult<T> | null>
    /** Supply the owner of the rendered context. Null means the caller must stop. */
    runProtected: (
        ownerUserId: string,
        operation: () => Promise<Response>,
        options?: { waitForIdle: boolean },
    ) => Promise<Response | null>
}

export const ParticipantSessionContext = createContext<ParticipantSessionAccess | null>(null)

ParticipantSessionContext.displayName = 'ParticipantSessionContext'

export function useParticipantSession() {
    const session = useContext(ParticipantSessionContext)

    if (!session) {
        throw new Error('ParticipantSessionBoundary is required')
    }
    return session
}

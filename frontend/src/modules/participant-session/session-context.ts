'use client'

import { createContext, useContext } from 'react'

export interface ParticipantSessionAccess {
    ownerUserId: string
    /** Supply the owner of the rendered context. Null means the caller must stop. */
    runProtected: (
        ownerUserId: string,
        operation: () => Promise<Response>,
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

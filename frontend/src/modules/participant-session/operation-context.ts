/** Reserved for recovery. This boundary only checks ownership and removes context. */
export const participantOperationContextKey = 'eventhub-participant-operation'
export const participantAccessDisabledKey = 'eventhub-participant-access-disabled'

export function clearParticipantOperationContext() {
    try {
        sessionStorage.removeItem(participantOperationContextKey)
    } catch {
        // Storage may be unavailable. Protected access still requires the API.
    }
}

export function reconcileParticipantOperationOwner(ownerUserId: string) {
    try {
        const saved = sessionStorage.getItem(participantOperationContextKey)

        if (saved === null) {
            return
        }

        const context: unknown = JSON.parse(saved)

        if (
            typeof context !== 'object' ||
            context === null ||
            !('ownerUserId' in context) ||
            context.ownerUserId !== ownerUserId
        ) {
            clearParticipantOperationContext()
        }
    } catch {
        clearParticipantOperationContext()
    }
}

export type ParticipantAccessBlock = 'expired' | 'revokeUnconfirmed' | 'signedOut'

export function getParticipantAccessBlock(): ParticipantAccessBlock | null {
    try {
        const block = sessionStorage.getItem(participantAccessDisabledKey)

        if (block === null || block === 'signedOut' || block === 'expired') {
            return block
        }
        return 'revokeUnconfirmed'
    } catch {
        return null
    }
}

export function setParticipantAccessBlock(block: ParticipantAccessBlock | null) {
    try {
        if (block !== null) {
            sessionStorage.setItem(participantAccessDisabledKey, block)
        } else {
            sessionStorage.removeItem(participantAccessDisabledKey)
        }
    } catch {
        // The mounted boundary also keeps the access decision in memory.
    }
}

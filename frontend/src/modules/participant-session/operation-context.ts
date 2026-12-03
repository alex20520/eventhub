/** Reserved for recovery. This boundary only checks ownership and removes context. */
export const participantOperationContextKey = 'eventhub-participant-operation'
export const cancellationOperationContextKey = 'eventhub-participant-cancellations'
export const paymentOperationContextKey = 'eventhub-participant-payment'
export const participantAccessDisabledKey = 'eventhub-participant-access-disabled'

export function clearRegistrationOperationContext() {
    try {
        sessionStorage.removeItem(participantOperationContextKey)
    } catch {
        // Storage may be unavailable. Protected access still requires the API.
    }
}

export function clearParticipantOperationContext() {
    clearRegistrationOperationContext()

    try {
        sessionStorage.removeItem(cancellationOperationContextKey)
        sessionStorage.removeItem(paymentOperationContextKey)
    } catch {
        // Хранилище вкладки может быть недоступно.
    }
}

export function reconcileParticipantOperationOwner(ownerUserId: string) {
    for (const key of [
        participantOperationContextKey,
        cancellationOperationContextKey,
        paymentOperationContextKey,
    ]) {
        try {
            const saved = sessionStorage.getItem(key)

            if (saved === null) {
                continue
            }

            const context: unknown = JSON.parse(saved)

            if (
                typeof context !== 'object' ||
                context === null ||
                !('ownerUserId' in context) ||
                context.ownerUserId !== ownerUserId
            ) {
                sessionStorage.removeItem(key)
            }
        } catch {
            try {
                sessionStorage.removeItem(key)
            } catch {
                // Проверка доступа на сервере обязательна и при недоступном storage.
            }
        }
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

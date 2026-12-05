import type { ParticipantAccessBlock } from '#/modules/participant-session/operation-context'

type SessionChange =
    | { email: string; ownerUserId: string; roles: readonly string[]; status: 'authenticated' }
    | { status: 'loading' | ParticipantAccessBlock }

const sessionChangeEvent = 'eventhub-participant-session-change'

export function publishParticipantSession(change: SessionChange, source: unknown) {
    globalThis.dispatchEvent(new CustomEvent(sessionChangeEvent, { detail: { change, source } }))
}

export function subscribeParticipantSession(
    source: unknown,
    onChange: (change: SessionChange) => void,
) {
    const listener = (event: Event) => {
        const { detail } = event as CustomEvent<{ change: SessionChange; source: unknown }>

        if (detail.source !== source) {
            onChange(detail.change)
        }
    }

    globalThis.addEventListener(sessionChangeEvent, listener)
    return () => globalThis.removeEventListener(sessionChangeEvent, listener)
}

const cookieChangeKey = 'eventhub-participant-cookie-change'

type CookieChange = 'login' | 'revokeUnconfirmed' | 'signedOut' | 'signingOut'

export function notifyCookieChange(change: CookieChange) {
    try {
        localStorage.removeItem(cookieChangeKey)
        localStorage.setItem(cookieChangeKey, change)
    } catch {
        // При недоступном хранилище защищённое чтение всё равно проверяет владельца cookie.
    }
}

export function cookieLoginSinceLogout() {
    try {
        return localStorage.getItem(cookieChangeKey) === 'login'
    } catch {
        return false
    }
}

export function subscribeCookieChange(listener: (change: CookieChange) => void) {
    function receive(event: StorageEvent) {
        const change = event.newValue

        if (
            event.key === cookieChangeKey &&
            (change === 'login' ||
                change === 'signingOut' ||
                change === 'signedOut' ||
                change === 'revokeUnconfirmed')
        ) {
            listener(change)
        }
    }

    globalThis.addEventListener('storage', receive)
    return () => globalThis.removeEventListener('storage', receive)
}

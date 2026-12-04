import type { ParticipantAccessBlock } from '#/modules/participant-session/operation-context'

type SessionChange =
    | { ownerUserId: string; email: string; status: 'authenticated' }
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

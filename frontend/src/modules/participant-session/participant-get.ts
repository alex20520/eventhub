import type { ParticipantSessionAccess } from '#/modules/participant-session/session-context'

export type ParticipantReadSession = Pick<ParticipantSessionAccess, 'ownerUserId' | 'runProtected'>

export async function participantGet(
    { ownerUserId, runProtected }: ParticipantReadSession,
    path: `/api/participant/${string}`,
    request?: { readonly signal?: AbortSignal },
) {
    return runProtected(
        ownerUserId,
        async () =>
            fetch(path, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'x-participant-owner-id': ownerUserId },
                signal: request?.signal,
            }),
        { waitForIdle: true },
    )
}

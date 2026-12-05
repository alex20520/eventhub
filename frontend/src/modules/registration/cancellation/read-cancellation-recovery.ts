import type { Locale } from '#/i18n/messages'
import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { zMyRegistrationResponse } from '@repo/api/schemas'

import { participantGet } from '#/modules/participant-session/participant-get'

export async function readCancellationRecovery(
    session: ParticipantReadSession,
    registrationId: string,
    locale: Locale,
) {
    const search = new URLSearchParams({ locale })
    const response = await participantGet(
        session,
        `/api/participant/registrations/${encodeURIComponent(registrationId)}?${search}`,
    )

    if (response?.status === 429) {
        return {
            status: 'limited' as const,
            retryAfter: response.headers.get('Retry-After'),
            body: await response.json().catch(() => null),
        }
    }

    if (response?.status !== 200) {
        throw new Error('cabinet_cancellation_refresh_failed')
    }

    const { registration } = zMyRegistrationResponse.parse(await response.json())

    if (registration.registrationId !== registrationId) {
        throw new Error('cabinet_cancellation_refresh_mismatch')
    }

    return { status: 'read' as const, registration }
}

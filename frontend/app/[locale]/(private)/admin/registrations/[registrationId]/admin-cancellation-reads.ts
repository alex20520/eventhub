import type { Locale } from '#/i18n/messages'
import type { readCancellationPreview } from '#/modules/registration/cancellation/read-cancellation-preview'
import type { readCancellationRecovery } from '#/modules/registration/cancellation/read-cancellation-recovery'

import { zRegistrationHistoryPage } from '@repo/api/schemas'

import { participantGet } from '#/modules/participant-session/participant-get'

export const readAdminRecovery: typeof readCancellationRecovery = async (
    session,
    registrationId,
    locale,
) => {
    const response = await readHistory(session, registrationId, locale)

    if (response?.status === 429) {
        return {
            status: 'limited',
            retryAfter: response.headers.get('Retry-After'),
            body: await response.json().catch(() => null),
        }
    }
    return {
        status: 'read',
        registration: await registrationFromResponse(response, registrationId),
    }
}

export const readAdminPreview: typeof readCancellationPreview = async (
    session,
    { context, locale, registrationId },
) => {
    const response = await readHistory(session, registrationId, locale, context)
    return registrationFromResponse(response, registrationId)
}

async function readHistory(
    session: Parameters<typeof participantGet>[0],
    registrationId: string,
    locale: Locale,
    context?: { signal: AbortSignal },
) {
    const search = new URLSearchParams({ locale, page: '1' })
    return participantGet(
        session,
        `/api/participant/management-registrations/${encodeURIComponent(registrationId)}/history?${search}`,
        context,
    )
}

async function registrationFromResponse(response: Response | null, registrationId: string) {
    if (response?.status !== 200) {
        throw new Error('admin_cancellation_read_failed')
    }

    const { registration } = zRegistrationHistoryPage.parse(await response.json())

    if (registration.registrationId !== registrationId) {
        throw new Error('admin_cancellation_read_mismatch')
    }
    return registration
}

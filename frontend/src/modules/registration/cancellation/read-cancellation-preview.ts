import type { Locale } from '#/i18n/messages'
import type { ParticipantReadSession } from '#/modules/participant-session/participant-get'

import { zErrorResponse, zMyRegistrationResponse } from '@repo/api/schemas'

import { participantGet } from '#/modules/participant-session/participant-get'

const registrationSchema = zMyRegistrationResponse.shape.registration
const participantSchema = registrationSchema.shape.participant
const cancellationPreviewResponseSchema = zMyRegistrationResponse.extend({
    registration: registrationSchema.extend({
        participant: participantSchema.extend({
            name: participantSchema.shape.name.nullish().transform((name) => name ?? ''),
        }),
    }),
})

export async function readCancellationPreview(
    session: ParticipantReadSession,
    {
        context,
        locale,
        registrationId,
    }: {
        context: { signal: AbortSignal }
        locale: Locale
        registrationId: string
    },
) {
    const search = new URLSearchParams({ locale })
    const response = await participantGet(
        session,
        `/api/participant/registrations/${encodeURIComponent(registrationId)}?${search}`,
        context,
    )

    if (response?.status === 404) {
        const error = zErrorResponse.safeParse(await response.json())

        if (error.success && error.data.error.code === 'registration_not_found') {
            return null
        }
    }

    if (response?.status !== 200) {
        throw new Error('cabinet_cancellation_preview_failed')
    }

    const { registration } = cancellationPreviewResponseSchema.parse(await response.json())

    if (registration.registrationId !== registrationId) {
        throw new Error('cabinet_cancellation_preview_failed')
    }

    return registration
}

import type { z } from 'zod'

import type { ParticipantActionResult } from '#/modules/participant-session/action-result'

import { zErrorResponse } from '@repo/api/schemas'

const publicError = zErrorResponse.shape.error
    .pick({ code: true, details: true, requestId: true })
    .partial({ details: true, requestId: true })

export async function actionResult<T>(
    response: Response,
    schema: z.ZodType<T>,
): Promise<ParticipantActionResult<T>> {
    const body: unknown = await response.json()

    if (response.ok) {
        return { kind: 'accepted', status: response.status, data: schema.parse(body) }
    }

    const error = publicError.parse(
        body !== null && typeof body === 'object' && 'error' in body ? body.error : undefined,
    )

    if (response.status === 429) {
        return {
            kind: 'limited',
            status: 429,
            error,
            retryAfter: response.headers.get('Retry-After'),
        }
    }
    return {
        kind: response.status >= 500 ? 'unknown' : 'rejected',
        status: response.status,
        error,
        retryAfter: null,
    }
}

export const invalidActionOrigin = {
    kind: 'rejected',
    status: 403,
    error: { code: 'invalid_origin' },
    retryAfter: null,
} as const

import type { NextRequest } from 'next/server'

import type { SessionCookies } from '#/server/participant-session'

import {
    zCreateGroupPaymentBody,
    zCreateGroupPaymentHeaderIdempotencyKey,
    zErrorResponse,
} from '@repo/api/schemas'
import { NextResponse } from 'next/server'
import { z } from 'zod'

import { CabinetSessionError, getParticipantCabinet } from '#/server/cabinet-adapter'
import {
    errorResponse,
    isSameOrigin,
    participantOwnerPreconditionHeader,
    privateHeaders,
} from '#/server/participant-http'

import 'server-only'

const refusalCodes = new Set([
    'registration_group_not_found',
    'invalid_payment_request',
    'payment_version_conflict',
    'payment_not_available',
    'payment_already_accounted',
    'idempotency_key_conflict',
])

function paymentResponse(result: {
    data: unknown
    error: unknown
    response: Response | undefined
}) {
    const status = result.response?.status

    if (status === 401) {
        return errorResponse(401, 'unauthorized')
    }

    if (
        (status === 200 || status === 201 || status === 202) &&
        result.error === undefined &&
        result.data !== undefined
    ) {
        return NextResponse.json(result.data, { status, headers: privateHeaders })
    }

    if (status === 404 || status === 409 || status === 422) {
        const parsed = zErrorResponse.safeParse(result.error)
        const code = parsed.success ? parsed.data.error.code : undefined

        if (code !== undefined && refusalCodes.has(code)) {
            return errorResponse(status, code)
        }
    }
    return errorResponse(502, 'payment_unavailable')
}

export async function handleCreateGroupPayment(request: NextRequest, groupId: string) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    const input = await request.json().catch(() => null)
    return groupPaymentCommand(
        groupId,
        input,
        request.headers.get('idempotency-key'),
        request.headers.get(participantOwnerPreconditionHeader),
        request.cookies,
    )
}

export async function groupPaymentCommand(
    groupId: string,
    input: unknown,
    rawKey: unknown,
    rawOwner: unknown,
    store?: SessionCookies,
) {
    const owner = z.uuid().safeParse(rawOwner)

    if (!owner.success) {
        return errorResponse(428, 'participant_owner_precondition_required')
    }

    const key = zCreateGroupPaymentHeaderIdempotencyKey.safeParse(rawKey)

    if (
        typeof groupId !== 'string' ||
        !key.success ||
        key.data === undefined ||
        key.data.trim() === ''
    ) {
        return errorResponse(422, 'invalid_payment_request')
    }

    const body = zCreateGroupPaymentBody.strict().safeParse(input)

    if (!body.success) {
        return errorResponse(422, 'invalid_payment_request')
    }

    try {
        const cabinet = await getParticipantCabinet({
            store,
            ownerUserId: owner.data,
        })
        return paymentResponse(await cabinet.createGroupPayment(groupId, body.data, key.data))
    } catch (error) {
        if (error instanceof CabinetSessionError) {
            return errorResponse(error.status, error.code)
        }
        return errorResponse(502, 'payment_unavailable')
    }
}

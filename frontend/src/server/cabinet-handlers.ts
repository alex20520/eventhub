import type { ErrorResponse } from '@repo/api'
import type { NextRequest } from 'next/server'

import {
    zCancelRegistrationHeaderIdempotencyKey,
    zErrorResponse,
    zListMyRegistrationsPathLocale,
    zListMyRegistrationsQueryPage,
    zListMyRegistrationsQueryPeriod,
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

interface CabinetResult {
    data: unknown
    error: unknown
    response: Response | undefined
}

const cabinetErrorCodes = new Set([
    'registration_not_found',
    'registration_group_not_found',
    'invalid_registration_query',
    'invalid_cancellation_request',
    'registration_not_cancellable',
    'cancellation_closed',
    'idempotency_key_conflict',
    'rate_limited',
])

function safeCabinetError(value: unknown) {
    const parsed = zErrorResponse.safeParse(value)

    if (!parsed.success || !cabinetErrorCodes.has(parsed.data.error.code)) {
        return null
    }

    const upstream = parsed.data.error
    const { code } = upstream
    const error: Partial<Pick<ErrorResponse['error'], 'details' | 'requestId'>> &
        Pick<ErrorResponse['error'], 'code'> = { code }

    if (/^EH-REQ-[a-f0-9]{24}$/.test(upstream.requestId)) {
        error.requestId = upstream.requestId
    }

    const retryAfter = zErrorResponse.shape.error.shape.details.shape.retry_after.safeParse(
        upstream.details.retry_after,
    )
    const { reason } = upstream.details

    if (retryAfter.success && retryAfter.data !== undefined) {
        error.details = { retry_after: retryAfter.data }
    }

    if (
        code === 'registration_not_cancellable' &&
        (reason === 'expired' || reason === 'cancelled')
    ) {
        error.details = { ...error.details, reason }
    }

    return error
}

function cabinetResponse(result: CabinetResult) {
    const status = result.response?.status

    if (status === 401) {
        // Пока запрос выполнялся, браузер мог получить cookie уже другого аккаунта.
        return errorResponse(401, 'unauthorized')
    }

    if (status === 200 && result.error === undefined && result.data !== undefined) {
        return NextResponse.json(result.data, {
            headers: {
                ...privateHeaders,
                Date: result.response?.headers.get('date') ?? new Date().toUTCString(),
            },
        })
    }

    if (status !== 404 && status !== 409 && status !== 422 && status !== 429) {
        return errorResponse(502, 'cabinet_unavailable')
    }

    const error = safeCabinetError(result.error)

    if (!error) {
        return errorResponse(502, 'cabinet_unavailable')
    }

    const response = NextResponse.json({ error }, { status, headers: privateHeaders })
    const retryAfter = result.response?.headers.get('retry-after')

    if (
        status === 429 &&
        retryAfter !== undefined &&
        retryAfter !== null &&
        /^\d+$/.test(retryAfter) &&
        Number.isSafeInteger(Number(retryAfter)) &&
        Number(retryAfter) >= 1
    ) {
        response.headers.set('Retry-After', retryAfter)
    }

    return response
}

async function handleCabinetRequest(
    request: NextRequest,
    operation: (
        cabinet: Awaited<ReturnType<typeof getParticipantCabinet>>,
    ) => Promise<CabinetResult>,
) {
    const owner = z.uuid().safeParse(request.headers.get(participantOwnerPreconditionHeader))

    if (!owner.success) {
        return errorResponse(428, 'participant_owner_precondition_required')
    }

    try {
        const cabinet = await getParticipantCabinet({
            store: request.cookies,
            ownerUserId: owner.data,
        })
        return cabinetResponse(await operation(cabinet))
    } catch (error) {
        if (error instanceof CabinetSessionError) {
            return errorResponse(error.status, error.code)
        }

        return errorResponse(502, 'cabinet_unavailable')
    }
}

function readLocale(request: NextRequest) {
    const values = request.nextUrl.searchParams.getAll('locale')
    return zListMyRegistrationsPathLocale.safeParse(values.length === 1 ? values[0] : undefined)
}

export async function handleListCabinetRegistrations(request: NextRequest) {
    const locale = readLocale(request)
    const periods = request.nextUrl.searchParams.getAll('period')
    const pages = request.nextUrl.searchParams.getAll('page')
    const period = zListMyRegistrationsQueryPeriod.safeParse(periods[0])
    const rawPage = pages[0]
    const decimalPage = rawPage === undefined || /^\d+$/.test(rawPage)
    const page = zListMyRegistrationsQueryPage.safeParse(
        rawPage === undefined ? undefined : Number(rawPage),
    )

    if (
        !locale.success ||
        !period.success ||
        period.data === 'all' ||
        !decimalPage ||
        !page.success ||
        periods.length > 1 ||
        pages.length > 1
    ) {
        return errorResponse(422, 'invalid_cabinet_request')
    }

    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.listRegistrations(locale.data, { period: period.data, page: page.data }),
    )
}

export async function handleGetCabinetRegistration(request: NextRequest, registrationId: string) {
    const locale = readLocale(request)

    if (!locale.success) {
        return errorResponse(422, 'invalid_cabinet_request')
    }

    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.getRegistration(locale.data, registrationId),
    )
}

export async function handleGetOwnActiveEventRegistration(request: NextRequest, eventId: string) {
    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.getOwnActiveEventRegistration(eventId),
    )
}

export async function handleGetCabinetRegistrationGroup(request: NextRequest, groupId: string) {
    const locale = readLocale(request)

    if (!locale.success) {
        return errorResponse(422, 'invalid_cabinet_request')
    }

    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.getRegistrationGroup(locale.data, groupId),
    )
}

export async function handleGetGroupPaymentStatus(request: NextRequest, groupId: string) {
    return handleCabinetRequest(request, async (cabinet) => cabinet.getGroupPaymentStatus(groupId))
}

export async function handleCancelCabinetRegistration(
    request: NextRequest,
    registrationId: string,
) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    const rawKey = request.headers.get('idempotency-key')
    const key = zCancelRegistrationHeaderIdempotencyKey.safeParse(rawKey ?? undefined)

    if (!key.success || key.data === undefined || key.data.trim() === '') {
        return errorResponse(422, 'invalid_cancellation_request')
    }

    const idempotencyKey = key.data

    try {
        const body = await request.text()

        if (body.length > 0) {
            return errorResponse(422, 'invalid_cancellation_request')
        }
    } catch {
        return errorResponse(422, 'invalid_cancellation_request')
    }

    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.cancelRegistration(registrationId, idempotencyKey),
    )
}

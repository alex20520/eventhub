import type { ErrorResponse } from '@repo/api'
import type { NextRequest } from 'next/server'

import {
    zCancelRegistrationHeaderIdempotencyKey,
    zErrorResponse,
    zListCabinetEventsQueryPage,
    zListCabinetEventsQueryPeriod,
    zListMyRegistrationsPathLocale,
    zListMyRegistrationsQueryPage,
    zListMyRegistrationsQueryPeriod,
} from '@repo/api/schemas'
import { NextResponse } from 'next/server'
import { z } from 'zod'

import { CabinetSessionError, getParticipantCabinet } from '#/server/cabinet-adapter'
import { readCheckoutSnapshot } from '#/server/checkout-snapshot'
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
    'export_unavailable',
    'export_in_progress',
    'event_not_found',
    'invalid_management_query',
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

    if (status === 403) {
        return errorResponse(403, 'forbidden')
    }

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

    if (status !== 404 && status !== 409 && status !== 422 && status !== 429 && status !== 503) {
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

async function runCabinetOperation(
    expectedOwner: unknown,
    operation: (
        cabinet: Awaited<ReturnType<typeof getParticipantCabinet>>,
    ) => Promise<CabinetResult>,
    store?: NextRequest['cookies'],
    respond: (result: CabinetResult) => Response = cabinetResponse,
) {
    const owner = z.uuid().safeParse(expectedOwner)

    if (!owner.success) {
        return errorResponse(428, 'participant_owner_precondition_required')
    }

    try {
        const cabinet = await getParticipantCabinet({
            store,
            ownerUserId: owner.data,
        })
        return respond(await operation(cabinet))
    } catch (error) {
        if (error instanceof CabinetSessionError) {
            return errorResponse(error.status, error.code)
        }

        return errorResponse(502, 'cabinet_unavailable')
    }
}

async function handleCabinetRequest(
    request: NextRequest,
    operation: Parameters<typeof runCabinetOperation>[1],
) {
    return runCabinetOperation(
        request.headers.get(participantOwnerPreconditionHeader),
        operation,
        request.cookies,
    )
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

export async function handleListCabinetEvents(request: NextRequest) {
    const locale = readLocale(request)
    const periods = request.nextUrl.searchParams.getAll('period')
    const pages = request.nextUrl.searchParams.getAll('page')
    const period = zListCabinetEventsQueryPeriod.safeParse(periods[0])
    const rawPage = pages[0]
    const decimalPage = rawPage === undefined || /^[1-9]\d*$/.test(rawPage)
    const page = zListCabinetEventsQueryPage.safeParse(
        rawPage === undefined ? undefined : Number(rawPage),
    )

    if (
        !locale.success ||
        !period.success ||
        !decimalPage ||
        !page.success ||
        periods.length > 1 ||
        pages.length > 1
    ) {
        return errorResponse(422, 'invalid_cabinet_request')
    }
    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.listEvents(locale.data, { period: period.data, page: page.data }),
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

export async function handleGetCabinetEventRegistration(request: NextRequest, groupId: string) {
    const locale = readLocale(request)

    if (!locale.success) {
        return errorResponse(422, 'invalid_cabinet_request')
    }

    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.getEventRegistration(locale.data, groupId),
    )
}

export async function handleCancelCabinetRegistration(
    request: NextRequest,
    registrationId: string,
) {
    if (!isSameOrigin(request)) {
        return errorResponse(403, 'invalid_origin')
    }

    try {
        const body = await request.text()

        if (body.length > 0) {
            return errorResponse(422, 'invalid_cancellation_request')
        }
    } catch {
        return errorResponse(422, 'invalid_cancellation_request')
    }

    return cancelCabinetPlace(
        registrationId,
        request.headers.get('idempotency-key') ?? undefined,
        request.headers.get(participantOwnerPreconditionHeader),
        request.cookies,
    )
}

export async function cancelCabinetPlace(
    registrationId: string,
    rawKey: unknown,
    expectedOwner: unknown,
    store?: NextRequest['cookies'],
) {
    if (typeof registrationId !== 'string') {
        return errorResponse(422, 'invalid_cancellation_request')
    }

    const key = zCancelRegistrationHeaderIdempotencyKey.safeParse(rawKey)

    if (!key.success || key.data === undefined || key.data.trim() === '') {
        return errorResponse(422, 'invalid_cancellation_request')
    }

    const idempotencyKey = key.data

    return runCabinetOperation(
        expectedOwner,
        async (cabinet) => cabinet.cancelRegistration(registrationId, idempotencyKey),
        store,
    )
}

export async function handleGetCheckoutSnapshot(request: NextRequest, groupId: string) {
    const locale = readLocale(request)

    if (!locale.success) {
        return errorResponse(422, 'invalid_cabinet_request')
    }

    return handleCabinetRequest(request, async (cabinet) =>
        readCheckoutSnapshot(cabinet, locale.data, groupId),
    )
}

export async function handleManagementEvents(request: NextRequest, eventId?: string) {
    const search = request.nextUrl.searchParams
    const locale = readLocale(request)
    const scope = search.get('scope')
    const page = search.get('page')
    const status = search.get('status')

    if (
        !locale.success ||
        (scope !== 'admin' && scope !== 'organizer') ||
        page === null ||
        !/^[1-9]\d*$/.test(page) ||
        Number(page) > 2_147_483_647 ||
        (eventId === undefined ? search.size !== 3 : search.size !== 4 || status === null)
    ) {
        return errorResponse(422, 'invalid_management_query')
    }
    return handleCabinetRequest(request, async (cabinet) =>
        eventId === undefined
            ? cabinet.listManagementEvents(scope, locale.data, Number(page))
            : cabinet.listManagementParticipants(
                  scope,
                  eventId,
                  locale.data,
                  Number(page),
                  status ?? 'confirmed',
              ),
    )
}

export async function handleRegistrationHistory(request: NextRequest, registrationId: string) {
    const search = request.nextUrl.searchParams
    const locale = readLocale(request)
    const page = search.get('page')

    if (
        !locale.success ||
        page === null ||
        !/^[1-9]\d*$/.test(page) ||
        Number(page) > 2_147_483_647 ||
        search.size !== 2
    ) {
        return errorResponse(422, 'invalid_management_query')
    }
    return handleCabinetRequest(request, async (cabinet) =>
        cabinet.getRegistrationHistory(registrationId, locale.data, Number(page)),
    )
}

export async function handleEmployeeOccupancySummary(request: NextRequest, eventId: string) {
    return runCabinetOperation(
        request.headers.get(participantOwnerPreconditionHeader),
        async (cabinet) => cabinet.getEmployeeOccupancySummary(eventId),
        request.cookies,
        (result) => {
            const status = result.response?.status
            const error = zErrorResponse.safeParse(result.error)
            const code = error.success ? error.data.error.code : undefined

            if (
                (status === 404 && code === 'feature_not_available') ||
                (status === 403 && code === 'feature_access_denied')
            ) {
                return errorResponse(status, code)
            }
            return cabinetResponse(result)
        },
    )
}

export async function handleParticipantExport(request: NextRequest, sourceId: string) {
    const search = request.nextUrl.searchParams
    const scope = search.get('scope')
    const status = search.get('status') ?? 'confirmed'

    if (
        (scope !== 'admin' && scope !== 'organizer') ||
        search.getAll('scope').length !== 1 ||
        search.getAll('status').length > 1 ||
        [...search.keys()].some((key) => key !== 'scope' && key !== 'status')
    ) {
        return errorResponse(422, 'invalid_management_query')
    }
    return runCabinetOperation(
        request.headers.get(participantOwnerPreconditionHeader),
        async (cabinet) => cabinet.exportParticipants(scope, sourceId, status, request.signal),
        request.cookies,
        (result) => {
            if (result.response?.status !== 200) {
                const upstream = zErrorResponse.safeParse(result.error).data?.error

                if (
                    upstream &&
                    !cabinetErrorCodes.has(upstream.code) &&
                    /^EH-REQ-[a-f0-9]{24}$/.test(upstream.requestId) &&
                    result.response &&
                    result.response.status >= 400 &&
                    ![401, 403].includes(result.response.status)
                ) {
                    return NextResponse.json(
                        { error: { code: 'export_failed', requestId: upstream.requestId } },
                        { status: result.response.status, headers: privateHeaders },
                    )
                }
                return cabinetResponse(result)
            }

            const { headers } = result.response
            const length = headers.get('content-length') ?? ''
            const disposition = headers.get('content-disposition') ?? ''

            if (
                !/^[1-9]\d*$/.test(length) ||
                !Number.isSafeInteger(Number(length)) ||
                !(result.data instanceof ReadableStream) ||
                headers.get('content-type')?.split(';')[0] !== 'text/csv' ||
                !/^attachment; filename="participants-[0-9a-f-]{36}\.csv"$/i.test(disposition)
            ) {
                void result.response.body?.cancel()
                return errorResponse(502, 'export_unavailable')
            }
            return new Response(result.data, {
                headers: {
                    ...privateHeaders,
                    'Content-Type': 'text/csv; charset=UTF-8',
                    'Content-Disposition': disposition,
                    'Content-Length': length,
                    'X-Export-Bytes': length,
                },
            })
        },
    )
}

import { setTimeout } from 'node:timers/promises'

const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const registrationId = '019b1000-0000-7000-8000-000000000003'
const groupId = '019b1000-0000-7000-8000-000000000004'
const expiresAt = '2099-12-10T12:00:00Z'

function sendError(response, status, code) {
    response.statusCode = status
    response.end(
        JSON.stringify({
            error: {
                code,
                message: 'SECRET foreign participant foreign@example.test',
                details: { email: 'foreign@example.test' },
                requestId: 'EH-REQ-000000000000000000000001',
            },
        }),
    )
}

function registration(locale, token) {
    const title = locale === 'en' ? 'Cabinet event' : 'Событие кабинета'
    return {
        registrationId,
        groupId,
        eventId: 'cabinet-event',
        isGroupAuthor: true,
        participant: { name: 'Cabinet participant', email: 'cabinet@example.test' },
        event: {
            title: token === 'cabinet-owner-b' ? 'Cabinet event B' : title,
            url: `/api/v1/${locale}/events/cabinet-event`,
            startsAt: '2099-12-10T12:00:00Z',
            endsAt: null,
            timezone: 'Europe/Moscow',
            published: true,
            lastReschedule: null,
        },
        status: 'confirmed',
        createdAt: '2099-12-01T10:00:00Z',
        holdExpiresAt: null,
        amountMinor: 0,
        currency: null,
        cancellation: null,
        financial: null,
        payment: null,
        refund: null,
        actions: {
            cancel: {
                allowed: true,
                reason: null,
                cutoffAt: '2099-12-10T11:45:00Z',
                financialConsequence: {
                    status: 'not_required',
                    reason: 'free_seat',
                    amountMinor: 0,
                    currency: null,
                },
            },
            pay: null,
        },
    }
}

function revokeSession(response, token) {
    if (token === 'cabinet-revoke-error' || token === 'cabinet-revoke-expired') {
        sendError(
            response,
            token === 'cabinet-revoke-expired' ? 401 : 503,
            token === 'cabinet-revoke-expired' ? 'unauthorized' : 'unavailable',
        )
        return
    }

    response.statusCode = 204
    response.end()
}

function handleSession(request, response, token) {
    if (request.method === 'DELETE') {
        revokeSession(response, token)
    } else if (token === 'cabinet-expired') {
        sendError(response, 401, 'unauthorized')
    } else if (token === 'cabinet-identity-error') {
        sendError(response, 503, 'unavailable')
    } else {
        response.end(
            JSON.stringify({
                user: {
                    id:
                        token === 'cabinet-owner-b'
                            ? '019b1000-0000-7000-8000-000000000002'
                            : ownerUserId,
                    email:
                        token === 'cabinet-owner-b'
                            ? 'cabinet-b@example.test'
                            : 'cabinet@example.test',
                    roles: ['ROLE_PARTICIPANT'],
                },
                expiresAt,
            }),
        )
    }
}

function handleNotFoundFixture(response, token, resource) {
    if (!token?.startsWith('cabinet-404-')) {
        return false
    }

    const expectedCode =
        resource === 'registrations' ? 'registration_not_found' : 'registration_group_not_found'

    if (token === 'cabinet-404-malformed') {
        response.statusCode = 404
        response.end(JSON.stringify({ error: { code: expectedCode } }))
    } else if (token === 'cabinet-404-invalid-json') {
        response.statusCode = 404
        response.end('{')
    } else if (token === 'cabinet-404-unknown') {
        sendError(response, 404, 'unknown_backend_error')
    } else if (token === 'cabinet-404-wrong-resource') {
        sendError(
            response,
            404,
            resource === 'registrations'
                ? 'registration_group_not_found'
                : 'registration_not_found',
        )
    } else {
        sendError(response, 404, expectedCode)
    }
    return true
}

async function handleList(response, url, token, locale) {
    if (token === 'cabinet-list-slow') {
        await setTimeout(2000)
    }

    if (token === 'cabinet-list-malformed') {
        response.end(JSON.stringify({ items: [], pagination: { totalItems: 0 } }))
        return
    }

    const page = Number(url.searchParams.get('page'))

    if (token === 'cabinet-navigation') {
        const period = url.searchParams.get('period')
        const validQuery =
            (period === 'current' || period === 'past') &&
            Number.isInteger(page) &&
            page >= 1 &&
            page <= 2_147_483_647 &&
            url.searchParams.get('page_size') === '20' &&
            url.searchParams.size === 3

        if (!validQuery) {
            sendError(response, 422, 'invalid_registration_query')
            return
        }

        const place = registration(locale, token)
        place.eventId = 'catalog-one'
        place.event.url = `/api/v1/${locale}/events/catalog-one`
        place.event.title = `${locale}: ${period}, page ${page}`
        response.end(
            JSON.stringify({
                items: page <= 3 ? [place] : [],
                pagination: { page, pageSize: 20, totalItems: 45 },
            }),
        )
        return
    }

    const emptyPeriod = token === 'cabinet-list-empty'
    const emptyPage = token === 'cabinet-list-empty-page' && page > 1
    const populatedTotalItems = emptyPage ? 21 : 1
    const totalItems = emptyPeriod ? 0 : populatedTotalItems
    response.end(
        JSON.stringify({
            items: emptyPeriod || emptyPage ? [] : [registration(locale, token)],
            pagination: { page, pageSize: 20, totalItems },
        }),
    )
}

async function handleRead(response, url, token, match) {
    const [, locale, resource, id] = match

    if (handleNotFoundFixture(response, token, resource)) {
        return
    }

    if (!token?.startsWith('cabinet-') || token === 'cabinet-read-expired') {
        sendError(response, 401, 'unauthorized')
    } else if (token === 'cabinet-read-error') {
        sendError(response, 503, 'unavailable')
    } else if (resource === 'registrations' && id === undefined) {
        await handleList(response, url, token, locale)
    } else if (resource === 'registrations' && id === registrationId) {
        response.end(JSON.stringify({ registration: registration(locale, token) }))
    } else if (resource === 'registration-groups' && id === groupId) {
        const place = registration(locale, token)
        response.end(
            JSON.stringify({
                group: {
                    groupId,
                    eventId: place.eventId,
                    isGroupAuthor: true,
                    event: place.event,
                    amountMinor: 0,
                    currency: null,
                    holdExpiresAt: null,
                    seats: [place],
                },
            }),
        )
    } else {
        sendError(
            response,
            404,
            resource === 'registrations'
                ? 'registration_not_found'
                : 'registration_group_not_found',
        )
    }
}

async function createFixtureSession(request, response) {
    let body = ''

    for await (const chunk of request) {
        body += chunk
    }

    const { email } = JSON.parse(body)
    const token = email === 'cabinet-b@example.test' ? 'cabinet-owner-b' : 'cabinet-owner'
    response.statusCode = 201
    response.end(JSON.stringify({ token, expiresAt }))
}

/** Фикстуры проверяют маршруты Next и generated SDK, а не авторизацию Symfony. */
export async function handleCabinetFixture(request, response, url) {
    const token = request.headers.authorization?.replace(/^Bearer /, '')

    if (url.pathname === '/api/v1/auth/email-codes' && request.method === 'POST') {
        response.statusCode = 202
        response.end()
        return true
    }

    if (url.pathname === '/api/v1/auth/sessions' && request.method === 'POST') {
        await createFixtureSession(request, response)
        return true
    }

    if (url.pathname === '/api/v1/auth/session' && token?.startsWith('cabinet-')) {
        handleSession(request, response, token)
        return true
    }

    if (url.pathname === '/api/v1/registrations' && request.method === 'POST') {
        sendError(response, 401, 'unauthorized')
        return true
    }

    const match =
        /^\/api\/v1\/(ru|en)\/me\/(registrations|registration-groups)(?:\/([^/]+))?$/.exec(
            url.pathname,
        )

    if (!match) {
        return false
    }

    await handleRead(response, url, token, match)
    return true
}

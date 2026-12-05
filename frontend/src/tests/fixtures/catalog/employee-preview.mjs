const expiresAt = '2099-12-10T12:00:00Z'
const rolesByToken = {
    'cabinet-employee-organizer': ['ROLE_ORGANIZER', 'ROLE_EMPLOYEE'],
    'cabinet-employee-admin': ['ROLE_ADMIN', 'ROLE_EMPLOYEE'],
    'cabinet-employee-only': ['ROLE_EMPLOYEE'],
    'cabinet-employee-ordinary': ['ROLE_ORGANIZER'],
}

function error(response, status, code) {
    response.statusCode = status
    response.end(
        JSON.stringify({
            error: {
                code,
                message: 'SECRET foreign@example.test',
                details: {},
                requestId: 'EH-REQ-000000000000000000000001',
            },
        }),
    )
}

function event(token, locale) {
    return {
        eventId: 'cabinet-event',
        title: locale === 'ru' ? 'Рабочее событие' : 'Management event',
        startsAt: expiresAt,
        endsAt: null,
        timezone: 'Europe/Moscow',
        published: true,
        lastReschedule: null,
        capacity: 10,
        occupiedSeats: 2,
        availability: {
            availableSeats: 8,
            canRegister: true,
            reason: null,
            calculatedAt: expiresAt,
        },
        warning: null,
        features: {
            occupancySummaryAvailable: [
                'cabinet-employee-admin',
                'cabinet-employee-organizer',
            ].includes(token),
        },
    }
}

function occupancySnapshot(id) {
    const scenarios = {
        'preview-conflict': {
            confirmedSeats: 11,
            occupiedSeats: 12,
            availableSeats: 0,
            capacityConflict: true,
        },
        'preview-expired-hold': { heldSeats: 0, occupiedSeats: 1, availableSeats: 9 },
    }
    return {
        eventId: id,
        capacity: 10,
        confirmedSeats: 1,
        heldSeats: 1,
        occupiedSeats: 2,
        availableSeats: 8,
        capacityConflict: false,
        calculatedAt: expiresAt,
        ...scenarios[id],
    }
}

/** Ответы проверяют интеграцию маршрута и SDK; политику прав проверяет backend. */
export function handleEmployeePreviewFixture(request, response, url) {
    const token = request.headers.authorization?.replace(/^Bearer /, '')
    const roles = rolesByToken[token]

    if (!roles) {
        return false
    }

    if (url.pathname === '/api/v1/auth/session') {
        response.end(
            JSON.stringify({
                user: {
                    id: '019b1000-0000-7000-8000-000000000001',
                    email: 'employee@example.test',
                    roles: ['ROLE_PARTICIPANT', ...roles],
                },
                expiresAt,
            }),
        )
        return true
    }

    const summary = /^\/api\/v1\/events\/([^/]+)\/occupancy-summary$/.exec(url.pathname)

    if (summary) {
        const id = decodeURIComponent(summary[1])

        if (id === 'preview-expired') {
            error(response, 401, 'unauthorized')
        } else if (id === 'preview-disabled') {
            error(response, 404, 'feature_not_available')
        } else if (
            !roles.includes('ROLE_EMPLOYEE') ||
            roles.length === 1 ||
            id === 'preview-denied'
        ) {
            error(response, 403, 'feature_access_denied')
        } else if (id === 'preview-missing') {
            error(response, 404, 'event_not_found')
        } else if (id === 'preview-error') {
            error(response, 503, 'unavailable')
        } else {
            response.end(JSON.stringify(occupancySnapshot(id)))
        }
        return true
    }

    const management =
        /^\/api\/v1\/(admin|organizer)\/events(?:\/cabinet-event\/participants)?$/.exec(
            url.pathname,
        )

    if (!management) {
        return false
    }

    if (!roles.includes(management[1] === 'admin' ? 'ROLE_ADMIN' : 'ROLE_ORGANIZER')) {
        error(response, 403, 'forbidden')
        return true
    }

    const snapshot = event(token, url.searchParams.get('locale'))
    const pagination = {
        page: 1,
        pageSize: 20,
        totalItems: url.pathname.endsWith('/participants') ? 0 : 1,
    }
    response.end(
        JSON.stringify(
            url.pathname.endsWith('/participants')
                ? { event: snapshot, items: [], pagination, calculatedAt: expiresAt }
                : { items: [snapshot], pagination },
        ),
    )
    return true
}

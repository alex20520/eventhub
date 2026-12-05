import { handleCabinetFixture } from './cabinet.mjs'
import { handleEmployeePreviewFixture } from './employee-preview.mjs'

const scenarios = new Map()
const expiresAt = '2099-12-10T12:00:00Z'

function sendSession(request, response, scenario) {
    if (request.method === 'DELETE') {
        response.writeHead(204).end()
        return
    }

    const roles = ['ROLE_PARTICIPANT']

    if (scenario.role !== null) {
        roles.push(scenario.role === 'admin' ? 'ROLE_ADMIN' : 'ROLE_ORGANIZER')
    }

    response.end(
        JSON.stringify({
            user: { id: scenario.ownerUserId, email: 'management@example.test', roles },
            expiresAt,
        }),
    )
}

async function handleControl(request, response, token) {
    if (request.method === 'PUT') {
        let body = ''

        for await (const chunk of request) {
            body += chunk
        }

        const {
            ownerUserId = '019b1000-0000-7000-8000-000000000001',
            role,
            status = 200,
            totalItems,
        } = JSON.parse(body)
        scenarios.set(token, { role, status, totalItems, ownerUserId, requests: [] })
        response.writeHead(204).end()
    } else if (request.method === 'PATCH') {
        let body = ''

        for await (const chunk of request) {
            body += chunk
        }

        Object.assign(scenarios.get(token), JSON.parse(body))
        response.writeHead(204).end()
    } else if (request.method === 'DELETE') {
        scenarios.delete(token)
        response.writeHead(204).end()
    } else {
        response.end(JSON.stringify(scenarios.get(token)?.requests ?? []))
    }
}

/** Изолированный журнал проверяет вызовы SDK на сервере, невидимые браузерному route(). */
export async function handleManagementRoutesFixture(request, response, url) {
    const control = /^\/fixtures\/management-routes\/(cabinet-routes-[a-f0-9-]+)$/.exec(
        url.pathname,
    )

    if (control) {
        await handleControl(request, response, control[1])
        return true
    }

    const token = request.headers.authorization?.replace(/^Bearer /, '')
    const scenario = scenarios.get(token)

    if (!scenario) {
        return false
    }

    if (url.pathname === '/api/v1/auth/session') {
        sendSession(request, response, scenario)
        return true
    }

    if (
        !/^\/api\/v1\/(?:(?:admin|organizer)\/|registrations\/[^/]+\/cancellation$)/.test(
            url.pathname,
        )
    ) {
        return false
    }

    scenario.requests.push({ method: request.method, path: url.pathname, search: url.search })

    if (request.method === 'POST') {
        response.statusCode = 403
        response.end(
            JSON.stringify({
                error: {
                    code: 'forbidden',
                    message: 'forbidden',
                    details: {},
                    requestId: 'EH-REQ-000000000000000000000001',
                },
            }),
        )
        return true
    }

    if (scenario.status !== 200) {
        const code = {
            401: 'unauthorized',
            403: 'forbidden',
            404: url.pathname.endsWith('/history') ? 'registration_not_found' : 'event_not_found',
        }[scenario.status]
        response.statusCode = scenario.status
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
        return true
    }

    const delegated = Object.create(request)
    const events = /^\/api\/v1\/(?:admin|organizer)\/events$/.test(url.pathname)

    if (scenario.totalItems !== undefined && !url.pathname.endsWith('/history')) {
        const end = response.end.bind(response)

        response.end = (body) => {
            const snapshot = JSON.parse(body)
            const page = Number(url.searchParams.get('page') ?? 1)
            snapshot.pagination = { page, pageSize: 20, totalItems: scenario.totalItems }

            if (page > Math.ceil(scenario.totalItems / 20)) {
                snapshot.items = []
            }

            for (const item of snapshot.items) {
                const field = events ? 'title' : 'participantName'
                item[field] += ` · ${page}`
            }
            return end(JSON.stringify(snapshot))
        }
    }

    delegated.headers = {
        ...request.headers,
        authorization: `Bearer cabinet-${events ? 'employee' : 'management'}-${scenario.role}`,
    }
    return events
        ? handleEmployeePreviewFixture(delegated, response, url)
        : handleCabinetFixture(delegated, response, url)
}

const groupId = '019b1000-0000-7000-8000-000000000004'
const registrationId = '019b1000-0000-7000-8000-000000000003'

/** Явные факты API для проверки веб-маршрута; права Symfony проверяются отдельно. */
export function handlePaymentResultFixture(request, response, url) {
    const match = /^\/api\/v1\/registration-groups\/([^/]+)\/payment-status$/.exec(url.pathname)

    if (!match || request.method !== 'GET') {
        return false
    }

    const token = request.headers.authorization?.replace(/^Bearer /, '')

    if (match[1] !== groupId || token === 'cabinet-owner-b') {
        response.statusCode = 404
        response.end(
            JSON.stringify({
                error: {
                    code: 'registration_group_not_found',
                    message: 'SECRET foreign participant foreign@example.test',
                    details: {
                        amountMinor: 918_273_645,
                        redirectUrl: 'https://gateway.example.test/private',
                    },
                    requestId: 'EH-REQ-000000000000000000000001',
                },
            }),
        )
        return true
    }

    if (token === 'cabinet-result-read-expired') {
        response.statusCode = 401
        response.end(JSON.stringify({ error: { code: 'unauthorized' } }))
        return true
    }

    const expired = token === 'cabinet-result-expired'
    const pending = token === 'cabinet-result-pending'
    const paid = expired || pending
    const status = paid ? 'pending_payment' : 'confirmed'
    const snapshot = {
        groupId,
        eventId: 'cabinet-event',
        paymentVersion: 1,
        amountMinor: pending ? 9900 : 0,
        currency: paid ? 'RUB' : null,
        holdExpiresAt: paid ? (expired ? '2026-01-01T12:15:00Z' : '2099-12-03T10:15:00Z') : null,
        seats: [
            {
                registrationId,
                status,
                effectiveStatus: expired ? 'expired' : status,
                amountMinor: paid ? 9900 : 0,
                currency: paid ? 'RUB' : null,
            },
        ],
        payment: null,
        offer: null,
    }

    if (token === 'cabinet-result-mismatch') {
        snapshot.groupId = '019b1000-0000-7000-8000-000000000099'
    }

    response.end(JSON.stringify(snapshot))
    return true
}

const registrationId = '019b1000-0000-7000-8000-000000000003'

export function handleOwnEventBooking(request, response, url) {
    if (!/^\/api\/v1\/me\/events\/[^/]+\/registration$/.test(url.pathname)) {
        return false
    }

    const token = request.headers.authorization?.replace(/^Bearer /, '')
    const status = token === 'cabinet-own-pending' ? 'pending_payment' : 'confirmed'
    const hasSeat = token === 'cabinet-own-confirmed' || token === 'cabinet-own-pending'

    if (token === 'cabinet-own-error') {
        response.statusCode = 503
        response.end(JSON.stringify({ error: { message: 'private@example.test' } }))
    } else {
        response.end(
            JSON.stringify({
                registration: hasSeat
                    ? {
                          registrationId,
                          status,
                          holdExpiresAt:
                              status === 'pending_payment' ? '2099-12-10T12:00:00Z' : null,
                      }
                    : null,
            }),
        )
    }
    return true
}

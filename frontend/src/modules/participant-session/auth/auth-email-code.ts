/**
 * One fixed same-origin request for both the initial email code and its resend. The callers stay
 * separate because their UI outcomes differ: AuthEmail maps 422 to the email field, while a resend
 * treats every refusal except 429 as a lost network request. Only the transport and Retry-After
 * parsing are shared.
 */
export type EmailCodeRequestResult =
    | { retryAfter: string | null; status: 'rate-limited' }
    | { status: 'accepted' | 'forbidden' | 'invalid-email' | 'unavailable' }

function retryAfterSeconds(value: string | null): string | null {
    return value !== null && /^\d+$/.test(value) ? value : null
}

export async function requestParticipantEmailCode(email: string): Promise<EmailCodeRequestResult> {
    try {
        const response = await fetch('/api/participant/email-codes', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ email }),
            cache: 'no-store',
        })

        if (response.status === 202) {
            return { status: 'accepted' }
        }

        if (response.status === 403) {
            return { status: 'forbidden' }
        }

        if (response.status === 422) {
            return { status: 'invalid-email' }
        }

        if (response.status === 429) {
            return {
                retryAfter: retryAfterSeconds(response.headers.get('Retry-After')),
                status: 'rate-limited',
            }
        }

        return { status: 'unavailable' }
    } catch {
        return { status: 'unavailable' }
    }
}

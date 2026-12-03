import { readFileSync } from 'node:fs'

// Storage state arrives only over stdin, never argv, environment, or logs.
try {
    const state = JSON.parse(readFileSync(0, 'utf8'))
    const session = state.cookies?.find((cookie) => cookie.name === 'eventhub-participant-session')

    if (!session?.value) {
        throw new Error('No participant session')
    }

    const headers = {
        Cookie: `${session.name}=${session.value}`,
        Origin: process.env.NEXT_PUBLIC_FRONT_URL,
        Host: new URL(process.env.NEXT_PUBLIC_FRONT_URL).host,
    }
    const url = 'http://proxy/api/participant/session'
    const revoke = await fetch(url, {
        method: 'DELETE',
        headers,
        signal: AbortSignal.timeout(10_000),
    })
    const read = await fetch(url, {
        headers,
        signal: AbortSignal.timeout(10_000),
    })

    if (revoke.status !== 204 || read.status !== 401) {
        throw new Error('Unconfirmed revocation')
    }

    process.stdout.write('REAL_SESSION_REVOKED delete=204 original_cookie_get=401\n')
} catch {
    console.error('Test-session revocation could not be confirmed; credentials were not logged.')
    process.exitCode = 1
}

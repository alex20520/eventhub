import { execFileSync } from 'node:child_process'

import { expect, test } from '@playwright/test'

const project = process.env.INGRESS_TEST_PROJECT ?? ''

if (project.length === 0 || (process.env.INGRESS_TEST_URL ?? '').length === 0) {
    throw new Error(
        'Run on a dedicated host: bash scripts/check-participant-ingress.sh --isolated-docker',
    )
}

function compose(...args: string[]) {
    return execFileSync(
        'docker',
        ['compose', '-p', project, '-f', 'docker-compose.ingress-test.yml', ...args],
        { cwd: '..', encoding: 'utf8' },
    ).trim()
}

function internalFetch(service: string, url: string, headers: Record<string, string> = {}) {
    const code = `const r = await fetch(${JSON.stringify(url)}, { headers: ${JSON.stringify(headers)} }); console.log(JSON.stringify({ status: r.status, body: await r.text() }))`
    return JSON.parse(
        compose('exec', '-T', service, 'node', '--input-type=module', '-e', code),
    ) as {
        body: string
        status: number
    }
}

function calls() {
    return JSON.parse(internalFetch('api', 'http://127.0.0.1:8000/calls').body) as {
        body: string
        headers: Record<string, string>
        path: string
    }[]
}

test('participant ingress closes direct ports and rejects unauthenticated internal requests', async () => {
    for (const service of ['frontend', 'api']) {
        const id = compose('ps', '-q', service)
        const containers = JSON.parse(
            execFileSync('docker', ['inspect', id], { encoding: 'utf8' }),
        ) as { HostConfig: { PortBindings: Record<string, unknown> | null } }[]
        const container = containers[0]!
        expect(Object.keys(container.HostConfig.PortBindings ?? {})).toEqual([])
    }

    const before = calls().length

    for (const path of ['/api/participant/session', '/ru/cabinet']) {
        const attempts: Record<string, string>[] = [
            {},
            { 'x-eventhub-client-ip': '192.0.2.1', 'x-eventhub-ingress-secret': '0'.repeat(64) },
            {
                'x-eventhub-client-ip': '192.0.2.1',
                'x-middleware-subrequest': 'proxy:proxy:proxy:proxy:proxy',
            },
        ]

        for (const headers of attempts) {
            const result = internalFetch('api', `http://frontend:3000${path}`, headers)
            expect(result.status).toBe(403)
            expect(JSON.parse(result.body)).toEqual({ error: { code: 'invalid_ingress' } })
        }
    }

    expect(calls()).toHaveLength(before)
})

test('participant ingress overwrites client source and secret before the Next.js handler', async ({
    request,
}) => {
    const before = calls().length
    const response = await request.post('/api/participant/email-codes', {
        headers: {
            Host: 'eventhub.127.0.0.1.nip.io',
            Origin: 'http://eventhub.127.0.0.1.nip.io',
            'X-EventHub-Client-IP': 'not-an-ip',
            'X-EventHub-Ingress-Secret': 'client-secret',
            Forwarded: 'for=192.0.2.100',
            'X-Forwarded-For': '192.0.2.100',
            'X-Real-IP': '192.0.2.100',
        },
        data: { email: 'ingress@example.test' },
    })
    expect(response.status()).toBe(202)
    expect(await response.text()).toBe('')
    expect(response.headers()['cache-control']).toBe('no-store')
    expect(JSON.stringify(response.headers())).not.toContain('x-eventhub')
    const recorded = calls()
    expect(recorded).toHaveLength(before + 1)
    expect(recorded.at(-1)?.path).toBe('/api/v1/auth/email-codes')
    expect(JSON.parse(recorded.at(-1)!.body)).toEqual({ email: 'ingress@example.test' })

    for (const header of [
        'x-eventhub-client-ip',
        'x-eventhub-ingress-secret',
        'forwarded',
        'x-real-ip',
    ]) {
        expect(recorded.at(-1)?.headers[header]).toBeUndefined()
    }

    const source = recorded.at(-1)?.headers['x-forwarded-for']
    expect(source).toBeTruthy()
    expect(source).not.toContain('192.0.2.100')
    expect(source).not.toContain(',')
})

test('participant ingress preserves the independent Origin check', async ({ request }) => {
    const before = calls().length
    const response = await request.post('/api/participant/email-codes', {
        headers: { Host: 'eventhub.127.0.0.1.nip.io', Origin: 'https://attacker.example' },
        data: { email: 'ingress@example.test' },
    })
    expect(response.status()).toBe(403)
    expect(await response.json()).toEqual({ error: { code: 'invalid_origin' } })
    expect(calls()).toHaveLength(before)
})

test('participant ingress never forwards the secret through the generic BFF rewrite or API host', async ({
    request,
}) => {
    const bffPath = process.env.NEXT_PUBLIC_BFF_PATH ?? '/bff-api'

    for (const [path, host] of [
        [`${bffPath}/api/v1/auth/email-codes`, 'eventhub.127.0.0.1.nip.io'],
        ['/api/v1/auth/email-codes', 'api.eventhub.127.0.0.1.nip.io'],
    ] as const) {
        const response = await request.post(path, {
            headers: { Host: host, 'X-EventHub-Ingress-Secret': 'client-secret' },
            data: { email: 'ingress@example.test' },
        })
        expect(response.status()).toBe(202)
        expect(calls().at(-1)?.headers['x-eventhub-ingress-secret']).toBeUndefined()
    }

    const secret = process.env.EVENTHUB_INGRESS_SECRET!
    const logs = compose('logs', '--no-color', 'frontend', 'proxy')
    expect(logs.includes(secret)).toBe(false)
})

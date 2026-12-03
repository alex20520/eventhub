import assert from 'node:assert/strict'
import { test } from 'node:test'

import { ingressHeaders } from './test-ingress-headers.mjs'

test('forged forwarding and ingress headers cannot select the source or secret', () => {
    const headers = ingressHeaders(
        {
            host: 'localhost:3301',
            origin: 'https://foreign.example',
            cookie: 'synthetic=session',
            connection: 'keep-alive, x-eventhub-client-ip',
            'x-eventhub-client-ip': '198.51.100.1',
            'x-eventhub-ingress-secret': 'forged',
            'x-forwarded-for': '198.51.100.1',
            'x-real-ip': '198.51.100.1',
            'x-forwarded-host': 'foreign.example',
            'x-forwarded-proto': 'https',
            forwarded: 'for=198.51.100.1',
            'x-middleware-subrequest': 'proxy:proxy:proxy:proxy:proxy',
        },
        '127.0.0.1',
        'server-only-test-secret',
    )
    assert.equal(headers['x-eventhub-ingress-secret'], 'server-only-test-secret')
    for (const name of ['x-eventhub-client-ip', 'x-forwarded-for', 'x-real-ip']) {
        assert.equal(headers[name], '127.0.0.1')
    }
    assert.equal(headers.host, 'localhost:3301')
    assert.equal(headers['x-forwarded-host'], 'localhost:3301')
    assert.equal(headers['x-forwarded-proto'], 'http')
    assert.equal(headers.origin, 'https://foreign.example')
    assert.equal(headers.cookie, 'synthetic=session')
    assert.equal(headers.forwarded, undefined)
    assert.equal(headers.connection, undefined)
    assert.equal(headers['x-middleware-subrequest'], undefined)
})

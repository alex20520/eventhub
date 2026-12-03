import type { ProxyFn } from '#/proxy/chain'

import { timingSafeEqual } from 'node:crypto'
import { isIP } from 'node:net'

export const participantIngress: ProxyFn = (request, response) => {
    const expected = process.env.EVENTHUB_INGRESS_SECRET ?? ''

    if (!/^[a-f0-9]{64}$/.test(expected)) {
        return Response.json(
            { error: { code: 'ingress_unavailable' } },
            { status: 503, headers: { 'Cache-Control': 'no-store' } },
        )
    }

    const supplied = request.headers.get('x-eventhub-ingress-secret') ?? ''
    const address = request.headers.get('x-eventhub-client-ip') ?? ''

    if (
        supplied.length !== expected.length ||
        !/^[a-f0-9]{64}$/.test(supplied) ||
        !timingSafeEqual(Buffer.from(supplied), Buffer.from(expected)) ||
        isIP(address) === 0
    ) {
        return Response.json(
            { error: { code: 'invalid_ingress' } },
            { status: 403, headers: { 'Cache-Control': 'no-store' } },
        )
    }

    return response
}

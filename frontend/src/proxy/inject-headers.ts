import type { NextRequest } from 'next/server'

import type { ProxyFn } from './chain'

import { NextResponse } from 'next/server'

export const injectHeaders: ProxyFn = (request: NextRequest) => {
    const requestHeaders = new Headers(request.headers)

    requestHeaders.set('x-url', request.url)
    // Секрет нужен только проверке ingress, а не обработчикам и BFF rewrite.
    requestHeaders.delete('x-eventhub-ingress-secret')

    return NextResponse.next({
        request: {
            headers: requestHeaders,
        },
    })
}

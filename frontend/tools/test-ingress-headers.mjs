// Только для host E2E: в приложении эту границу обеспечивает Nginx.
export function ingressHeaders(incoming, address, secret) {
    const headers = { ...incoming }
    const connectionHeaders = String(headers.connection ?? '').split(',')
    for (const name of [
        ...connectionHeaders,
        'connection',
        'keep-alive',
        'proxy-authenticate',
        'proxy-authorization',
        'te',
        'trailer',
        'transfer-encoding',
        'upgrade',
        'forwarded',
        'x-middleware-subrequest',
    ]) {
        delete headers[name.trim().toLowerCase()]
    }
    headers.host = incoming.host
    headers['x-eventhub-ingress-secret'] = secret
    headers['x-eventhub-client-ip'] = address
    headers['x-forwarded-for'] = address
    headers['x-real-ip'] = address
    headers['x-forwarded-host'] = incoming.host
    headers['x-forwarded-proto'] = 'http'
    return headers
}

export function sanitizeIngressEvent<T extends { request?: { headers?: Record<string, string> } }>(
    event: T,
): T {
    if (event.request?.headers !== undefined) {
        event.request.headers = Object.fromEntries(
            Object.entries(event.request.headers).filter(
                ([name]) => name.toLowerCase() !== 'x-eventhub-ingress-secret',
            ),
        )
    }

    return event
}

import * as Sentry from '@sentry/nextjs'
import { registerOTel } from '@vercel/otel'

import { serverEnvironment } from '#/env/server'
import { sanitizeIngressEvent } from '#/observability/sanitize-ingress-event'

export const onRequestError = Sentry.captureRequestError

export function register() {
    registerOTel({ serviceName: serverEnvironment.APP_NAME })

    if (process.env.NEXT_RUNTIME === 'nodejs') {
        Sentry.init({
            beforeSend: sanitizeIngressEvent,
            dataCollection: { httpHeaders: { deny: ['x-eventhub-ingress-secret'] } },
            dsn: serverEnvironment.SENTRY_DSN,
            environment: `${serverEnvironment.APP_ENV}-server`,
            tracesSampleRate: 1,
        })
    }
}

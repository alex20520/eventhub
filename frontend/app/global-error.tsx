'use client'

import * as Sentry from '@sentry/nextjs'
import { usePathname } from 'next/navigation'
import { useEffect } from 'react'

import { ServiceErrorScreen } from '#/components/eventhub/service-error-screen'
import logger from '#/observability/logger'

import '#/styles/globals.css'

interface GlobalErrorProps {
    error: Error & { digest?: string }
    reset: () => void
}

export default function GlobalError({ error }: GlobalErrorProps) {
    const locale = usePathname()?.split('/')[1] === 'en' ? 'en' : 'ru'

    useEffect(() => {
        logger.error(error)
        Sentry.captureException(error)
    }, [error])

    return (
        <html lang={locale}>
            <body>
                <ServiceErrorScreen locale={locale} />
            </body>
        </html>
    )
}

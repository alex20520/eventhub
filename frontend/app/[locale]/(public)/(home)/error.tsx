'use client'

import * as Sentry from '@sentry/nextjs'
import { usePathname } from 'next/navigation'
import { useEffect } from 'react'

import { ServiceErrorScreen } from '#/components/eventhub/service-error-screen'

interface ErrorProps {
    error: Error & { digest?: string }
    reset: () => void
}

export default function ErrorPage({ error }: Readonly<ErrorProps>) {
    const locale = usePathname()?.split('/')[1] === 'en' ? 'en' : 'ru'

    useEffect(() => {
        Sentry.captureException(error)
    }, [error])

    return <ServiceErrorScreen locale={locale} />
}

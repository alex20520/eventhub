import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { navigation } from '#/navigation/routes'
import { cabinetAuthHref } from '@/[locale]/(private)/cabinet/_components/cabinet-read'

import 'server-only'

export function CabinetRouteShell({
    children,
    loadingFallback,
    locale,
    ownerUserId,
    returnPath,
    showNavigation = true,
    title,
}: {
    children: ReactNode
    loadingFallback?: ReactNode
    locale: Locale
    ownerUserId: string | undefined
    returnPath: string
    showNavigation?: boolean
    title: string
}) {
    const labels = getMessages(locale)
    return (
        <ParticipantSessionBoundary
            authHref={cabinetAuthHref(locale, returnPath)}
            expectedOwnerUserId={ownerUserId}
            labels={labels.auth}
            loadingFallback={loadingFallback}
            returnPath={returnPath}
        >
            <section className="grid gap-6">
                <h1 className="font-display text-3xl">{title}</h1>
                {children}
                {showNavigation ? (
                    <nav aria-label={labels.cabinet.navigation} className="flex flex-wrap gap-4">
                        <Link
                            className="text-primary underline"
                            href={localizedPath(navigation.cabinet.href, locale)}
                            prefetch={false}
                        >
                            {labels.cabinet.back}
                        </Link>
                        <Link
                            className="text-primary underline"
                            href={localizedPath(navigation.catalog.href, locale)}
                        >
                            {labels.shell.catalog}
                        </Link>
                    </nav>
                ) : null}
            </section>
        </ParticipantSessionBoundary>
    )
}

export function CabinetReadError({
    locale,
    status,
}: {
    locale: Locale
    status: 'failed' | 'unavailable'
}) {
    const labels = getMessages(locale).cabinet
    return (
        <p role={status === 'failed' ? 'alert' : 'status'}>
            {status === 'unavailable' ? labels.unavailable : labels.failed}
        </p>
    )
}

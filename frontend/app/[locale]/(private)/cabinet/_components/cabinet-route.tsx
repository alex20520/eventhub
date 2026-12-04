import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'
import { connection } from 'next/server'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
import { cabinetAuthHref } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import { CabinetSessionBoundary } from '@/[locale]/(private)/cabinet/_components/cabinet-session-boundary'

import 'server-only'

export async function CabinetRouteShell({
    children,
    header,
    loadingFallback,
    locale,
    ownerUserId,
    recheckAccessOnRestore,
    retryServerReadOnFocus = false,
    returnPath,
    showNavigation = true,
    showSignOut,
    showTitle = true,
    title,
}: {
    children: ReactNode
    header?: ReactNode
    loadingFallback?: ReactNode
    locale: Locale
    ownerUserId: string | undefined
    recheckAccessOnRestore?: boolean
    retryServerReadOnFocus?: boolean
    returnPath: string
    showNavigation?: boolean
    showSignOut?: boolean
    showTitle?: boolean
    title: string
}) {
    await connection()
    const labels = getMessages(locale)
    return (
        <CabinetSessionBoundary
            key={returnPath}
            recheckAccessOnRestore={recheckAccessOnRestore}
            retryServerReadOnFocus={retryServerReadOnFocus}
            snapshotId={crypto.randomUUID()}
            authHref={cabinetAuthHref(locale, returnPath)}
            expectedOwnerUserId={ownerUserId}
            labels={labels.auth}
            loadingFallback={loadingFallback}
            returnPath={returnPath}
            showSignOut={showSignOut}
        >
            <section className="grid gap-6">
                {header ?? (showTitle ? <h1 className="font-display text-3xl">{title}</h1> : null)}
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
        </CabinetSessionBoundary>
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

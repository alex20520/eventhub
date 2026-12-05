import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'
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
        >
            <section
                className={typographyPresetVariants({
                    preset: 'body',
                    className: 'grid min-w-0 gap-6 wrap-anywhere',
                })}
            >
                {header ??
                    (showTitle ? (
                        <TypographyPreset as="h1" preset="page-title">
                            {title}
                        </TypographyPreset>
                    ) : null)}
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
        <TypographyPreset as="p" preset="body" role={status === 'failed' ? 'alert' : 'status'}>
            {status === 'unavailable' ? labels.unavailable : labels.failed}
        </TypographyPreset>
    )
}

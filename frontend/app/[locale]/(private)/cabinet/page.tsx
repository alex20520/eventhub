import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { CabinetList } from '@/[locale]/(private)/cabinet/_components/cabinet-list'
import { CabinetListSkeleton } from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'
import { readCabinetNavigation } from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import {
    CabinetReadError,
    CabinetRouteShell,
} from '@/[locale]/(private)/cabinet/_components/cabinet-route'

export const instant = false

interface CabinetPageProps {
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

export default async function CabinetPage(props: CabinetPageProps) {
    const locale = await getLocale()
    return (
        <Suspense fallback={<CabinetListSkeleton locale={locale} />}>
            <CabinetListRoute {...props} />
        </Suspense>
    )
}

async function CabinetListRoute({ searchParams }: CabinetPageProps) {
    const [locale, search] = await Promise.all([getLocale(), searchParams])
    const labels = getMessages(locale).cabinet
    const { href: returnPath, needsRedirect, page, period } = readCabinetNavigation(locale, search)

    if (needsRedirect) {
        redirect(returnPath)
    }

    const result = await readCabinetRoute(locale, returnPath, async (cabinet) =>
        cabinet.listRegistrations(locale, {
            period,
            page,
        }),
    )
    const isEmpty = result.status === 'ready' && result.data.pagination.totalItems === 0

    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            returnPath={returnPath}
            title={labels.title}
            loadingFallback={<CabinetListSkeleton locale={locale} />}
            showNavigation={!isEmpty}
        >
            {result.status === 'ready' ? (
                <CabinetList data={result.data} locale={locale} period={period} />
            ) : (
                <CabinetReadError locale={locale} status={result.status} />
            )}
        </CabinetRouteShell>
    )
}

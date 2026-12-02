import { redirect } from 'next/navigation'
import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { CabinetListHeader } from '@/[locale]/(private)/cabinet/_components/cabinet-list-header'
import { CabinetListReader } from '@/[locale]/(private)/cabinet/_components/cabinet-list-reader'
import { CabinetListSkeleton } from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'
import { readCabinetNavigation } from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'
import { readCabinetRoute } from '@/[locale]/(private)/cabinet/_components/cabinet-read'
import { CabinetRouteShell } from '@/[locale]/(private)/cabinet/_components/cabinet-route'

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
    return (
        <CabinetRouteShell
            locale={locale}
            ownerUserId={result.ownerUserId}
            returnPath={returnPath}
            title={labels.title}
            header={<CabinetListHeader locale={locale} />}
            loadingFallback={<CabinetListSkeleton locale={locale} />}
            showNavigation={false}
        >
            <CabinetListReader
                initialData={result.status === 'ready' ? result.data : undefined}
                locale={locale}
                period={period}
                page={page}
            />
        </CabinetRouteShell>
    )
}

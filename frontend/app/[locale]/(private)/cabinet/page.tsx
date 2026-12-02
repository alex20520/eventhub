import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'
import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
import {
    CabinetListEmpty,
    CabinetListSkeleton,
} from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'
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
    const period = search.period === 'past' ? 'past' : 'current'
    const query = new URLSearchParams()

    if (search.period === 'current' || search.period === 'past') {
        query.set('period', search.period)
    }

    if (
        typeof search.page === 'string' &&
        /^[1-9]\d*$/.test(search.page) &&
        Number(search.page) <= 2_147_483_647
    ) {
        query.set('page', search.page)
    }

    const returnPath = localizedPath(
        `${navigation.cabinet.href}${query.size > 0 ? `?${query}` : ''}`,
        locale,
    )
    const result = await readCabinetRoute(locale, returnPath, async (cabinet) =>
        cabinet.listRegistrations(locale, {
            period,
            page: Number(query.get('page') ?? 1),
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

function CabinetList({
    data,
    locale,
    period,
}: {
    data: MyRegistrationsResponse
    locale: Locale
    period: 'current' | 'past'
}) {
    const labels = getMessages(locale).cabinet

    if (data.pagination.totalItems === 0) {
        return <CabinetListEmpty locale={locale} period={period} />
    }

    if (data.items.length === 0) {
        return (
            <div className="grid gap-3">
                <p>{labels.emptyPage}</p>
                <Link
                    className="text-primary underline"
                    href={localizedPath(`${navigation.cabinet.href}?period=${period}`, locale)}
                    prefetch={false}
                >
                    {labels.firstPage}
                </Link>
            </div>
        )
    }
    return (
        <>
            <p className="text-muted-foreground">{labels.intro}</p>
            <ul className="grid gap-3">
                {data.items.map((item) => (
                    <li key={item.registrationId}>
                        <Link
                            className="text-primary underline"
                            href={localizedPath(
                                `/cabinet/registrations/${encodeURIComponent(item.registrationId)}`,
                                locale,
                            )}
                            prefetch={false}
                        >
                            {item.event.title}
                        </Link>
                    </li>
                ))}
            </ul>
        </>
    )
}

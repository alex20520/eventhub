import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { CabinetListCard } from '@/[locale]/(private)/cabinet/_components/cabinet-list-card'
import {
    CabinetPagination,
    CabinetPeriodNavigation,
} from '@/[locale]/(private)/cabinet/_components/cabinet-list-navigation'
import { CabinetListEmpty } from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'
import { cabinetListHref } from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'

export function CabinetList({
    data,
    locale,
    period,
}: {
    data: MyRegistrationsResponse
    locale: Locale
    period: 'current' | 'past'
}) {
    return (
        <>
            <CabinetPeriodNavigation locale={locale} period={period} />
            <CabinetListContent data={data} locale={locale} period={period} />
        </>
    )
}

function CabinetListContent({ data, locale, period }: Parameters<typeof CabinetList>[0]) {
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
                    href={cabinetListHref(locale, period)}
                    prefetch={false}
                >
                    {labels.firstPage}
                </Link>
            </div>
        )
    }

    const seen = new Set<string>()
    const items = data.items.filter((item) => {
        if (seen.has(item.registrationId)) {
            return false
        }

        seen.add(item.registrationId)
        return true
    })

    return (
        <>
            <ul aria-label={labels.title} className="grid gap-4">
                {items.map((item) => (
                    <li key={item.registrationId} className="min-w-0">
                        <CabinetListCard item={item} locale={locale} />
                    </li>
                ))}
            </ul>
            <CabinetPagination locale={locale} period={period} pagination={data.pagination} />
        </>
    )
}

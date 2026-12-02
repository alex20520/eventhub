import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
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
    const labels = getMessages(locale).cabinet

    if (data.pagination.totalItems === 0) {
        return <CabinetListEmpty locale={locale} period={period} />
    }

    if (data.items.length === 0) {
        return (
            <div className="grid gap-3">
                <CabinetPeriodNavigation locale={locale} period={period} />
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
            <CabinetPeriodNavigation locale={locale} period={period} />
            <p className="text-muted-foreground">{labels.intro}</p>
            <ul aria-label={labels.title} className="grid gap-3">
                {items.map((item) => (
                    <li key={item.registrationId} className="grid gap-1 wrap-anywhere">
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
                        <p>{item.participant.name}</p>
                        <p className="text-sm text-muted-foreground">{item.participant.email}</p>
                    </li>
                ))}
            </ul>
            <CabinetPagination locale={locale} period={period} pagination={data.pagination} />
        </>
    )
}

import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { NumberedPagination } from '@repo/core/pagination'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import {
    cabinetListHref,
    cabinetPagination,
} from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'

export function CabinetPeriodNavigation({
    locale,
    period,
}: {
    locale: Locale
    period: 'current' | 'past'
}) {
    const labels = getMessages(locale).cabinet
    return (
        <nav aria-label={labels.periodNavigation} className={`
            grid max-w-full grid-cols-2 justify-self-start rounded-sm border border-border bg-card
            p-1
        `}>
            {(['current', 'past'] as const).map((value) => (
                <Link key={value} className={`
                    inline-flex min-h-11 items-center justify-center rounded-xs px-3 py-2
                    text-center text-xs font-bold text-muted-foreground
                    hover:bg-muted
                    aria-[current=page]:bg-secondary aria-[current=page]:text-secondary-foreground
                    sm:px-4 sm:text-sm
                `} href={cabinetListHref(locale, value)} aria-current={value === period ? 'page' : undefined} prefetch={false}>
                    {value === 'current' ? labels.viewCurrent : labels.viewPast}
                </Link>
            ))}
        </nav>
    )
}

export function CabinetPagination({
    locale,
    pagination,
    period,
}: {
    locale: Locale
    pagination: MyRegistrationsResponse['pagination']
    period: 'current' | 'past'
}) {
    const labels = getMessages(locale).cabinet
    const { totalPages } = cabinetPagination(pagination)
    return (
        <NumberedPagination
            page={pagination.page}
            totalPages={totalPages}
            hrefForPage={(number) => cabinetListHref(locale, period, number)}
            label={labels.pagination}
            previousLabel={labels.previousPage}
            nextLabel={labels.nextPage}
            pageLabel={(number) =>
                labels.pagePosition
                    .replace('{page}', String(number))
                    .replace('{pages}', String(totalPages))
            }
            prefetch={false}
        />
    )
}

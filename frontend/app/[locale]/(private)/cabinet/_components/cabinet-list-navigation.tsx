import type { MyRegistrationsResponse } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import {
    Pagination,
    PaginationContent,
    PaginationItem,
    PaginationNext,
    PaginationPrevious,
} from '@repo/core/pagination'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import {
    cabinetListHref,
    cabinetPagination,
} from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'

const linkClassName = 'inline-flex min-h-11 items-center text-primary underline'

export function CabinetPeriodNavigation({
    locale,
    period,
}: {
    locale: Locale
    period: 'current' | 'past'
}) {
    const labels = getMessages(locale).cabinet
    return (
        <nav aria-label={labels.periodNavigation} className="flex flex-wrap gap-4">
            {(['current', 'past'] as const).map((value) => (
                <Link
                    key={value}
                    className={
                        value === period
                            ? 'inline-flex min-h-11 items-center font-semibold text-foreground'
                            : linkClassName
                    }
                    href={cabinetListHref(locale, value)}
                    aria-current={value === period ? 'page' : undefined}
                    prefetch={false}
                >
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
    const { nextPage, previousPage, totalPages } = cabinetPagination(pagination)

    if (totalPages <= 1 && previousPage === null) {
        return null
    }

    const pageLabel = labels.pagePosition
        .replace('{page}', String(pagination.page))
        .replace('{pages}', String(totalPages))

    return (
        <Pagination aria-label={labels.pagination}>
            <PaginationContent>
                {previousPage !== null && (
                    <PaginationItem>
                        <PaginationPrevious
                            href={cabinetListHref(locale, period, previousPage)}
                            prefetch={false}
                            rel="prev"
                            text={labels.previousPage}
                        />
                    </PaginationItem>
                )}
                <PaginationItem>{pageLabel}</PaginationItem>
                {nextPage !== null && (
                    <PaginationItem>
                        <PaginationNext
                            href={cabinetListHref(locale, period, nextPage)}
                            prefetch={false}
                            rel="next"
                            text={labels.nextPage}
                        />
                    </PaginationItem>
                )}
            </PaginationContent>
        </Pagination>
    )
}

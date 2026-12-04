'use client'

import type { MyRegistrationsResponse } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'
import type { CabinetEvents, CabinetPeriod } from '#/modules/cabinet/list'

import { NumberedPagination } from '@repo/core/pagination'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@repo/core/tabs'
import { useRouter } from 'next/navigation'

import { getMessages } from '#/i18n/messages'
import {
    cabinetListHref,
    cabinetPagination,
} from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'

export function CabinetPeriodNavigation({
    children,
    counts,
    locale,
    period,
}: {
    children?: ReactNode
    counts?: CabinetEvents['counts']
    locale: Locale
    period: CabinetPeriod
}) {
    const labels = getMessages(locale).cabinet
    const router = useRouter()
    const periods = ['current', 'past'] as const
    return (
        <Tabs
            value={period}
            className="min-w-0 gap-6"
            onValueChange={(value: unknown) => {
                if (value === 'current' || value === 'past') {
                    router.push(cabinetListHref(locale, value), { scroll: false })
                }
            }}
        >
            <TabsList aria-label={labels.periodNavigation} activateOnFocus={false} className={`
                h-[50px] w-full max-w-full justify-start gap-1 overflow-x-auto overflow-y-hidden
                rounded-sm border border-border bg-card p-1
                group-data-horizontal/tabs:h-[50px]
                sm:w-fit
            `}>
                {periods.map((value) => (
                    <TabsTrigger key={value} value={value} className={`
                        h-auto min-h-10 flex-none rounded-xs border-0 px-[15px] py-2 text-sm
                        font-bold text-muted-foreground
                        enabled:not-data-active:not-data-disabled:cursor-pointer
                        enabled:not-data-active:not-data-disabled:hover:bg-muted
                        data-active:pointer-events-none data-disabled:pointer-events-none
                        data-active:bg-secondary data-active:text-secondary-foreground
                        data-active:shadow-none
                        dark:data-active:bg-secondary dark:data-active:text-secondary-foreground
                    `}>
                        {labels.periods[value]}
                        {counts ? ` · ${counts[value]}` : ''}
                    </TabsTrigger>
                ))}
            </TabsList>
            {periods.map((value) => (
                <TabsContent key={value} value={value} className={`
                        grid min-w-0 gap-6
                        [[hidden]]:hidden
                    `} keepMounted>
                    {period === value ? children : null}
                </TabsContent>
            ))}
        </Tabs>
    )
}

export function CabinetPagination({
    locale,
    pagination,
    period,
}: {
    locale: Locale
    pagination: MyRegistrationsResponse['pagination']
    period: CabinetPeriod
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

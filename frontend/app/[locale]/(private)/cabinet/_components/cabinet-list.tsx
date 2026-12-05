import type { Locale } from '#/i18n/messages'
import type { CabinetEvents, CabinetPeriod } from '#/modules/cabinet/list'

import { typographyPresetVariants } from '@repo/core/typography'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { CabinetListCard } from '@/[locale]/(private)/cabinet/_components/cabinet-list-card'
import {
    CabinetPagination,
    CabinetPeriodNavigation,
} from '@/[locale]/(private)/cabinet/_components/cabinet-list-navigation'
import { CabinetListEmpty } from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'
import { cabinetListHref } from '@/[locale]/(private)/cabinet/_components/cabinet-navigation'
import { CabinetReschedule } from '@/[locale]/(private)/cabinet/_components/cabinet-reschedule'

export function CabinetList({
    data,
    locale,
    onAccepted,
    period,
}: {
    data: CabinetEvents
    locale: Locale
    period: CabinetPeriod
    onAccepted?: () => void
}) {
    const movedEvents = data.items.filter(
        (item, index, items) =>
            item.event.lastReschedule !== null &&
            items.findIndex((other) => other.eventId === item.eventId) === index,
    )
    return (
        <>
            {movedEvents.map((item) => (
                <CabinetReschedule key={item.eventId} event={item.event} locale={locale} summary />
            ))}
            <CabinetPeriodNavigation locale={locale} period={period} counts={data.counts}>
                <CabinetListContent
                    data={data}
                    locale={locale}
                    period={period}
                    onAccepted={onAccepted}
                />
            </CabinetPeriodNavigation>
        </>
    )
}

function CabinetListContent({
    data,
    locale,
    onAccepted,
    period,
}: Parameters<typeof CabinetList>[0]) {
    const labels = getMessages(locale).cabinet

    if (data.pagination.totalItems === 0) {
        return <CabinetListEmpty locale={locale} period={period} />
    }

    if (data.items.length === 0) {
        return (
            <div className={typographyPresetVariants({ preset: 'body', className: 'grid gap-3' })}>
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
        <div>
            <ul aria-label={labels.title} className={`
                grid gap-4
                md:gap-8
            `}>
                {items.map((item) => (
                    <li key={item.registrationId} className="min-w-0">
                        <CabinetListCard
                            ownerEmail={data.profile?.email}
                            members={data.groups?.[item.groupId]}
                            item={item}
                            locale={locale}
                            onAccepted={onAccepted}
                        />
                    </li>
                ))}
            </ul>
            <CabinetPagination locale={locale} period={period} pagination={data.pagination} />
        </div>
    )
}

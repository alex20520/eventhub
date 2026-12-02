import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { Skeleton } from '@repo/core/skeleton'
import { TicketIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'

export function CabinetListSkeleton({ locale }: { locale: Locale }) {
    return (
        <div role="status" aria-busy="true" data-cabinet-list-loading="" className="grid gap-6">
            <span className="sr-only">{getMessages(locale).cabinet.loading}</span>
            <div aria-hidden="true" className="grid gap-6">
                <Skeleton className={`
                    h-9 w-48 max-w-full
                    motion-reduce:animate-none
                `} />
                <Card className={`
                    grid min-h-80 grid-cols-1 content-center justify-items-center gap-5 p-6
                `}>
                    <Skeleton className={`
                        size-16 rounded-lg
                        motion-reduce:animate-none
                    `} />
                    <Skeleton className={`
                        h-8 w-96 max-w-full
                        motion-reduce:animate-none
                    `} />
                    <Skeleton className={`
                        h-4 w-80 max-w-full
                        motion-reduce:animate-none
                    `} />
                    <Skeleton className={`
                        h-4 w-64 max-w-full
                        motion-reduce:animate-none
                    `} />
                    <div className="flex w-full max-w-80 gap-3">
                        <Skeleton className={`
                            h-12 flex-1
                            motion-reduce:animate-none
                        `} />
                        <Skeleton className={`
                            h-12 flex-1
                            motion-reduce:animate-none
                        `} />
                    </div>
                </Card>
            </div>
        </div>
    )
}

export function CabinetListEmpty({
    locale,
    period,
}: {
    locale: Locale
    period: 'current' | 'past'
}) {
    const labels = getMessages(locale).cabinet
    const isCurrent = period === 'current'
    const title = isCurrent ? labels.emptyCurrentTitle : labels.emptyPastTitle
    const description = isCurrent ? labels.emptyCurrentDescription : labels.emptyPastDescription
    const otherPeriod = isCurrent ? 'past' : 'current'

    return (
        <Card className={`
            grid justify-items-center gap-5 px-5 py-10 text-center
            sm:px-12 sm:py-14
        `}>
            <div aria-hidden="true" className={`
                grid size-16 place-items-center rounded-lg bg-(--poster-lime)
                text-(--eventhub-hero-surface)
            `}>
                <TicketIcon className="size-9 -rotate-12" strokeWidth={1.4} />
            </div>
            <div className="grid max-w-xl gap-3">
                <h2 className="font-display text-2xl/snug tracking-tight">{title}</h2>
                <p className={`
                    mx-auto max-w-[48ch] text-sm/relaxed text-muted-foreground
                    sm:text-base
                `}>{description}</p>
            </div>
            <div className={`
                mt-1 flex w-full flex-col items-stretch gap-3
                sm:w-auto sm:flex-row sm:items-center
            `}>
                <Link
                    className={buttonVariants()}
                    href={localizedPath(navigation.catalog.href, locale)}
                >
                    {labels.browseEvents}
                </Link>
                <Link
                    className={buttonVariants({ variant: 'outline' })}
                    href={localizedPath(`${navigation.cabinet.href}?period=${otherPeriod}`, locale)}
                    prefetch={false}
                >
                    {isCurrent ? labels.viewPast : labels.viewCurrent}
                </Link>
            </div>
        </Card>
    )
}

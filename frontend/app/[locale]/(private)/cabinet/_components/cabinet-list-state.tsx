import type { Locale } from '#/i18n/messages'

import { Card } from '@repo/core/card'
import { Skeleton } from '@repo/core/skeleton'
import { TicketIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'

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
    period: 'cancelled' | 'current' | 'past'
}) {
    const labels = getMessages(locale).cabinet
    const titles = {
        current: labels.emptyCurrentTitle,
        past: labels.emptyPastTitle,
        cancelled: labels.emptyCancelledTitle,
    }
    const descriptions = {
        current: labels.emptyCurrentDescription,
        past: labels.emptyPastDescription,
        cancelled: labels.emptyCancelledDescription,
    }
    const title = titles[period]
    const description = descriptions[period]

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
        </Card>
    )
}

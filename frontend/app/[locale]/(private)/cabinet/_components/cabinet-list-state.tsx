import type { Locale } from '#/i18n/messages'

import { Card, CardContent } from '@repo/core/card'
import { Skeleton } from '@repo/core/skeleton'
import { TypographyPreset } from '@repo/core/typography'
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
                <Card className="min-h-80 justify-center">
                    <CardContent className="grid justify-items-center">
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
                    </CardContent>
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
        <Card className="text-center">
            <CardContent className="grid justify-items-center">
                <div aria-hidden="true" className={`
                    grid size-16 place-items-center rounded-lg bg-(--poster-lime)
                    text-(--eventhub-hero-surface)
                `}>
                    <TicketIcon className="size-9 -rotate-12" strokeWidth={1.4} />
                </div>
                <div className="grid max-w-xl gap-3">
                    <TypographyPreset as="h2" preset="section-title">
                        {title}
                    </TypographyPreset>
                    <TypographyPreset
                        as="p"
                        preset="body"
                        className="mx-auto max-w-[48ch] text-muted-foreground"
                    >
                        {description}
                    </TypographyPreset>
                </div>
            </CardContent>
        </Card>
    )
}

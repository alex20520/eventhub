import type { EmployeeOccupancySummary } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Card, CardContent } from '@repo/core/card'
import { TypographyPreset } from '@repo/core/typography'

import { Notice } from '#/components/eventhub/notice'
import { getMessages } from '#/i18n/messages'
import { ManagementCapacityWarning } from '#/modules/management/capacity-warning'
import { ManagementMetrics } from '#/modules/management/metrics'

export function EmployeeSummary({
    data,
    locale,
}: {
    data: EmployeeOccupancySummary
    locale: Locale
}) {
    const labels = getMessages(locale).management
    const calculatedAt = new Intl.DateTimeFormat(locale, {
        dateStyle: 'long',
        timeStyle: 'medium',
        timeZone: 'UTC',
    }).format(new Date(data.calculatedAt))
    const metrics = [
        [labels.capacity, data.capacity],
        [labels.summaryConfirmed, data.confirmedSeats],
        [labels.summaryHeld, data.heldSeats],
        [labels.occupiedSeats, data.occupiedSeats],
        [labels.available, data.availableSeats],
    ] as const

    return (
        <section aria-label={labels.occupancySummary} className="grid min-w-0 gap-4">
            <Card size="sm">
                <CardContent>
                    <dl className={`
                        grid gap-4
                        sm:grid-cols-2
                    `}>
                        <div className="min-w-0">
                            <TypographyPreset
                                as="dt"
                                preset="label"
                                className="text-muted-foreground"
                            >
                                {labels.eventId}
                            </TypographyPreset>
                            <TypographyPreset as="dd" preset="body" className="mt-2">
                                <TypographyPreset as="span" preset="technical-value">
                                    {data.eventId}
                                </TypographyPreset>
                            </TypographyPreset>
                        </div>
                        <div className="min-w-0">
                            <TypographyPreset
                                as="dt"
                                preset="label"
                                className="text-muted-foreground"
                            >
                                {labels.summaryCalculatedAt}
                            </TypographyPreset>
                            <TypographyPreset as="dd" preset="body" className="mt-2 wrap-anywhere">
                                <time dateTime={data.calculatedAt}>{calculatedAt} · UTC</time>
                            </TypographyPreset>
                        </div>
                    </dl>
                </CardContent>
            </Card>
            <ManagementMetrics locale={locale} metrics={metrics} className="lg:grid-cols-5" />
            {data.capacityConflict ? (
                <Notice role="alert" variant="warning" title={labels.capacityConflict}>
                    <ManagementCapacityWarning summary={data} locale={locale} />
                </Notice>
            ) : (
                <Notice variant="success" title={labels.summaryNoConflict} />
            )}
            <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                {labels.summarySnapshot}
            </TypographyPreset>
        </section>
    )
}

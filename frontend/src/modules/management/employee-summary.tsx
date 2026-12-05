import type { EmployeeOccupancySummary } from '@repo/api'

import type { Locale } from '#/i18n/messages'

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
            <dl className={`
                grid gap-4 rounded-md border bg-card p-4
                sm:grid-cols-2
                lg:p-5
            `}>
                <div className="min-w-0">
                    <dt className="text-xs font-bold text-muted-foreground">{labels.eventId}</dt>
                    <dd className="mt-2 font-mono text-sm wrap-anywhere">{data.eventId}</dd>
                </div>
                <div className="min-w-0">
                    <dt className="text-xs font-bold text-muted-foreground">
                        {labels.summaryCalculatedAt}
                    </dt>
                    <dd className="mt-2 text-sm">
                        <time dateTime={data.calculatedAt}>{calculatedAt} · UTC</time>
                    </dd>
                </div>
            </dl>
            <ManagementMetrics locale={locale} metrics={metrics} className="lg:grid-cols-5" />
            {data.capacityConflict ? (
                <Notice role="alert" variant="warning" title={labels.capacityConflict}>
                    <ManagementCapacityWarning summary={data} locale={locale} />
                </Notice>
            ) : (
                <Notice variant="success" title={labels.summaryNoConflict} />
            )}
            <p className="text-sm text-muted-foreground">{labels.summarySnapshot}</p>
        </section>
    )
}

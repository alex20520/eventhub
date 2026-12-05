import type { Locale } from '#/i18n/messages'

import { cn } from '#/utils/cn'

export function ManagementMetrics({
    className,
    locale,
    metrics,
}: {
    className?: string
    locale: Locale
    metrics: readonly (readonly [string, number])[]
}) {
    const number = new Intl.NumberFormat(locale)
    return (
        <dl className={cn(`
            grid grid-cols-2 gap-3
            lg:grid-cols-4 lg:gap-4
        `, className)}>
            {metrics.map(([label, value]) => (
                <div key={label} className={`
                    min-w-0 rounded-md border bg-card p-4
                    lg:p-5
                `}>
                    <dt className="text-xs font-bold wrap-anywhere text-muted-foreground">
                        {label}
                    </dt>
                    <dd className="mt-2 font-display text-2xl/tight wrap-anywhere tabular-nums">
                        {number.format(value)}
                    </dd>
                </div>
            ))}
        </dl>
    )
}

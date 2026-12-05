import type { Locale } from '#/i18n/messages'

import { Card, CardContent } from '@repo/core/card'
import { TypographyPreset } from '@repo/core/typography'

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
        <div className={cn(`
            grid grid-cols-2 gap-3
            lg:grid-cols-4 lg:gap-4
        `, className)}>
            {metrics.map(([label, value]) => (
                <Card key={label}>
                    <CardContent>
                        <dl>
                            <TypographyPreset
                                as="dt"
                                preset="metric-label"
                                className="wrap-anywhere text-muted-foreground"
                            >
                                {label}
                            </TypographyPreset>
                            <TypographyPreset
                                as="dd"
                                preset="metric-value"
                                className="mt-2 wrap-anywhere"
                            >
                                {number.format(value)}
                            </TypographyPreset>
                        </dl>
                    </CardContent>
                </Card>
            ))}
        </div>
    )
}

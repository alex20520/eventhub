import type { RegistrationCancellation } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'

import { getMessages } from '#/i18n/messages'
import { formatDateTime } from '#/utils/date'

export function CancellationSnapshot({
    cancellation,
    compact = false,
    locale,
    showHeading = true,
}: {
    cancellation: RegistrationCancellation
    compact?: boolean
    locale: Locale
    showHeading?: boolean
}) {
    const text = getMessages(locale).cabinet.cancellationSnapshot
    const dates = [
        { label: compact ? text.dateLabel : text.cancelledAt, value: cancellation.cancelledAt },
        {
            label: compact ? text.startLabel : text.eventStart,
            value: cancellation.startsAtAtCancellation,
        },
    ]

    const title = compact ? text.detailsTitle : text.title
    const row = compact ? 'grid gap-1 sm:grid-cols-2' : 'grid gap-1'

    return (
        <section
            aria-label={title}
            className={typographyPresetVariants({
                preset: 'body',
                className: 'grid gap-3 wrap-anywhere',
            })}
        >
            {showHeading && (
                <TypographyPreset as="h4" preset="label">
                    {title}
                </TypographyPreset>
            )}
            <dl className={showHeading ? 'grid gap-3' : 'mt-3 grid gap-3'}>
                {dates.map(({ label, value }) => (
                    <div key={label} className={row}>
                        <TypographyPreset as="dt" preset="label" className="text-muted-foreground">
                            {label}
                        </TypographyPreset>
                        <dd>
                            <time dateTime={value}>
                                {formatDateTime(new Date(value), locale, 'UTC')}
                            </time>
                            {' · UTC'}
                        </dd>
                    </div>
                ))}
                {!compact && (
                    <div className={row}>
                        <TypographyPreset as="dt" preset="label" className="text-muted-foreground">
                            {text.window}
                        </TypographyPreset>
                        <dd>{text.windows[cancellation.refundWindow]}</dd>
                    </div>
                )}
            </dl>
            {!compact && <p className="text-muted-foreground">{text.explanation}</p>}
        </section>
    )
}

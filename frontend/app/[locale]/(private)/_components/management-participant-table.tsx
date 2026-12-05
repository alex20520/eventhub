import type { ManagementParticipants } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { Scope } from '#/modules/management/participant-query'

import { Badge } from '@repo/core/badge'
import { cn } from '@repo/core/cn'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@repo/core/table'
import { TypographyPreset } from '@repo/core/typography'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { registrationCardHref } from '#/modules/management/participant-query'

const paymentVariants = {
    created: 'outline',
    uncertain: 'warning',
    pending: 'warning',
    succeeded: 'success',
    failed: 'destructive',
    expired: 'outline',
} as const

export function ManagementParticipantTable({
    data,
    locale,
    page,
    scope,
    status,
}: {
    data: ManagementParticipants
    locale: Locale
    page: number
    scope: Scope
    status: string
}) {
    const { cabinet, management: labels } = getMessages(locale)
    const time = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: data.event.timezone,
    })
    const columns = [
        labels.participant,
        labels.seatGroup,
        labels.registeredAt,
        labels.price,
        labels.statusLabel,
        labels.payment,
        labels.refund,
    ]
    return (
        <Table className={cn(typographyPresetVariants({ preset: 'table-secondary' }), `
            block w-full min-w-0
            xl:table xl:table-fixed
        `)} aria-label={labels.participants}>
            <TableHeader className={`
                sr-only bg-muted text-left tracking-wide text-muted-foreground uppercase
                xl:not-sr-only xl:table-header-group
            `}>
                <TableRow className="border-input">
                    {columns.map((label, index) => (
                        <TableHead key={label} className={`
                            px-3
                            ${index === 0 ? 'w-[22%]' : ''}
                        `}>
                            {label}
                        </TableHead>
                    ))}
                </TableRow>
            </TableHeader>
            <TableBody className={`
                block
                xl:table-row-group
            `}>
                {data.items.map((seat) => {
                    // API сохраняет порядок создания по уникальному attempt_number;
                    // время создания не передаётся, совпадение времён порядок не меняет.
                    const latestPayment = seat.payment.at(-1)
                    const statusVariants = {
                        confirmed: 'success',
                        pending_payment: 'warning',
                        expired: 'outline',
                        cancelled: 'outline',
                    } as const
                    const values = [
                        <>
                            <p className="font-bold">{seat.participantName}</p>
                            <TypographyPreset
                                as="p"
                                preset="table-secondary"
                                className="mt-1 text-muted-foreground"
                            >
                                {seat.participantEmail}
                            </TypographyPreset>
                        </>,
                        <>
                            {scope === 'admin' ? (
                                <Link
                                    className={cn(
                                        typographyPresetVariants({ preset: 'technical-value' }),
                                        `
                                            inline-flex min-h-11 items-center text-primary underline
                                            underline-offset-4
                                        `,
                                    )}
                                    prefetch={false}
                                    href={registrationCardHref(
                                        locale,
                                        seat.registrationId,
                                        page,
                                        status,
                                    )}
                                >
                                    {seat.registrationId}
                                </Link>
                            ) : (
                                <TypographyPreset as="span" preset="technical-value">
                                    {seat.registrationId}
                                </TypographyPreset>
                            )}
                            <TypographyPreset
                                as="p"
                                preset="table-secondary"
                                className="mt-1 font-mono text-muted-foreground"
                            >
                                {seat.groupId}
                            </TypographyPreset>
                        </>,
                        <>
                            <time dateTime={seat.createdAt}>
                                {time.format(new Date(seat.createdAt))}
                            </time>
                            <TypographyPreset
                                as="p"
                                preset="table-secondary"
                                className="mt-1 text-muted-foreground"
                            >
                                {data.event.timezone}
                            </TypographyPreset>
                        </>,
                        <TypographyPreset
                            key="price"
                            as="span"
                            preset="technical-value"
                            className="tabular-nums"
                        >
                            {eventPrice(seat, locale)}
                        </TypographyPreset>,
                        <Badge
                            key="status"
                            typography="inherit"
                            variant={statusVariants[seat.status]}
                        >
                            {labels.statuses[seat.status]}
                        </Badge>,
                        latestPayment ? (
                            <Badge
                                key="payment"
                                typography="inherit"
                                variant={paymentVariants[latestPayment.status]}
                            >
                                {labels.paymentStates[latestPayment.status]}
                            </Badge>
                        ) : (
                            labels.noOperations
                        ),
                        <>
                            {seat.refund.map((r) => (
                                <div key={r.refundId} className={`
                                    mb-1
                                    last:mb-0
                                `}>
                                    <Badge typography="inherit" variant="info">
                                        {cabinet.cancellationResult.refundStatuses[r.status]}
                                    </Badge>
                                </div>
                            ))}
                            {seat.financial
                                ? cabinet.cancellationResult.outcomes[seat.financial.status]
                                : seat.refund.length === 0 && labels.noOperations}
                        </>,
                    ]
                    return (
                        <TableRow key={seat.registrationId} className={`
                            block min-w-0 px-4 py-3 align-top
                            last:border-b-0
                            hover:bg-muted/40
                            xl:table-row xl:p-0
                        `}>
                            {columns.map((label, index) => (
                                <TableCell key={label} className={cn(`
                                    min-w-0 px-0 py-1.5 align-top wrap-anywhere
                                    xl:table-cell xl:px-3 xl:py-4 xl:text-left
                                `, index === 0 ? 'block pb-3 text-left' : 'flex items-start justify-between gap-4 text-right')}>
                                    <span aria-hidden="true" className={`
                                        max-w-1/2 shrink-0 text-left font-bold tracking-wide
                                        text-muted-foreground uppercase
                                        ${index === 0 ? 'hidden' : ''}
                                        xl:hidden
                                    `}>
                                        {label}
                                    </span>
                                    <div className="min-w-0">{values[index]}</div>
                                </TableCell>
                            ))}
                        </TableRow>
                    )
                })}
            </TableBody>
        </Table>
    )
}

import type { CancellationPayment, MyRegistrationGroupSeat, MyRegistrationItem } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { Card, CardContent } from '@repo/core/card'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { CancellationSnapshot } from '#/modules/registration/cancellation/snapshot'
import { financialStatusLabel, seatStates } from '#/modules/registration/registration-status'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { CabinetPlaceRecord } from '@/[locale]/(private)/cabinet/_components/cabinet-place-record'

function StatePanel({
    children,
    compact = false,
    title,
}: {
    children: ReactNode
    compact?: boolean
    title: string
}) {
    if (compact) {
        return (
            <dl className={`
                grid gap-1
                sm:grid-cols-2
            `}>
                <TypographyPreset as="dt" preset="label" className="text-muted-foreground">
                    {title}
                </TypographyPreset>
                <dd className="grid gap-1">{children}</dd>
            </dl>
        )
    }
    return (
        <section aria-label={title} className="min-w-0">
            <Card className="h-full wrap-anywhere">
                <CardContent className="grid">
                    <TypographyPreset as="h3" preset="section-title">
                        {title}
                    </TypographyPreset>
                    {children}
                </CardContent>
            </Card>
        </section>
    )
}

function PlacePayment({
    compact = false,
    item,
    locale,
}: {
    compact?: boolean
    item: MyRegistrationGroupSeat | MyRegistrationItem
    locale: Locale
}) {
    const labels = getMessages(locale)
    const text = labels.cabinet.place
    const statuses: Record<CancellationPayment['status'], string> = {
        created: labels.status.states.bookingProcessing,
        uncertain: labels.status.states.bookingProcessing,
        pending: labels.status.states.bookingProcessing,
        succeeded: labels.status.states.paymentPaid,
        failed: text.paymentFailed,
        expired: text.paymentExpired,
    }
    const payments = item.payment ?? []
    const reconciling = item.financial?.status === 'awaiting_reconciliation'
    const emptyLabel =
        BigInt(item.amountMinor) === 0n ? text.paymentNotRequired : text.paymentUnknown

    return (
        <StatePanel compact={compact} title={labels.status.payment}>
            {payments.length === 0 ? (
                <p>{emptyLabel}</p>
            ) : (
                <ul className="grid gap-3">
                    {payments.map((payment) => (
                        <li
                            key={payment.paymentId}
                            className={compact ? 'flex flex-wrap gap-x-2 gap-y-1' : 'grid gap-2'}
                        >
                            <p>{statuses[payment.status]}</p>
                            <p className="text-muted-foreground">{eventPrice(payment, locale)}</p>
                            {payment.reviewStatus === 'open' && !reconciling ? (
                                <p className="text-muted-foreground">{text.reconciliation}</p>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}
            {!compact && payments.length > 0 ? (
                <p className="text-muted-foreground">{text.paymentShare}</p>
            ) : null}
            {reconciling ? <p className="text-muted-foreground">{text.reconciliation}</p> : null}
        </StatePanel>
    )
}

function PlaceRefund({
    compact = false,
    item,
    locale,
}: {
    compact?: boolean
    item: MyRegistrationGroupSeat | MyRegistrationItem
    locale: Locale
}) {
    const labels = getMessages(locale)
    const text = labels.cabinet.place
    const refunds = item.refund ?? []
    const operationStatuses = {
        reserved: labels.status.states.paymentRefundPending,
        uncertain: labels.status.states.paymentRefundPending,
        succeeded: labels.status.states.paymentRefunded,
        failed: text.refundFailed,
    }
    const financialLabel =
        item.financial === null ? undefined : financialStatusLabel(item.financial.status, labels)
    const showFinancialLabel =
        financialLabel !== undefined &&
        (refunds.length === 0 ||
            refunds.some((refund) => operationStatuses[refund.status] !== financialLabel))

    return (
        <StatePanel compact={compact} title={text.refund}>
            {showFinancialLabel ? <p>{financialLabel}</p> : null}
            {refunds.length === 0 && item.financial === null ? <p>{text.refundUnknown}</p> : null}
            {refunds.length > 0 ? (
                <>
                    <ul className="grid gap-3">
                        {refunds.map((refund) => (
                            <li
                                key={refund.refundId}
                                className={
                                    compact ? 'flex flex-wrap gap-x-2 gap-y-1' : 'grid gap-2'
                                }
                            >
                                <p>{operationStatuses[refund.status]}</p>
                                <p className="text-muted-foreground">
                                    {eventPrice(refund, locale)}
                                </p>
                            </li>
                        ))}
                    </ul>
                    {!compact && <p className="text-muted-foreground">{text.refundPayer}</p>}
                </>
            ) : null}
        </StatePanel>
    )
}

export function CabinetPlace({
    item,
    locale,
    onAccepted,
    paymentNotice,
}: {
    item: MyRegistrationItem
    locale: Locale
    paymentNotice?: ReactNode
    onAccepted?: () => void
}) {
    const labels = getMessages(locale)
    const hasMoney =
        BigInt(item.amountMinor) > 0n ||
        (item.payment?.length ?? 0) > 0 ||
        (item.refund?.length ?? 0) > 0 ||
        (item.financial !== null && item.financial.status !== 'not_required')

    return (
        <CabinetPlaceRecord
            paymentNotice={paymentNotice}
            item={item}
            locale={locale}
            financialDetails={
                hasMoney ? (
                    <>
                        <section aria-label={labels.status.payment}>
                            <PlacePayment item={item} locale={locale} compact />
                            {(item.payment?.length ?? 0) > 0 ? (
                                <p className="mt-2 text-muted-foreground">
                                    {labels.cabinet.place.paymentShare}
                                </p>
                            ) : null}
                        </section>
                        <section aria-label={labels.cabinet.place.refund}>
                            <PlaceRefund item={item} locale={locale} compact />
                            {(item.refund?.length ?? 0) > 0 ? (
                                <p className="mt-2 text-muted-foreground">
                                    {labels.cabinet.place.refundPayer}
                                </p>
                            ) : null}
                        </section>
                    </>
                ) : undefined
            }
            onAccepted={onAccepted}
        />
    )
}

export function SeatReservationDetails({
    item,
    locale,
    timezone,
}: {
    item: MyRegistrationGroupSeat
    locale: Locale
    timezone: string
}) {
    const labels = getMessages(locale)
    const state = seatStates[item.status]
    const deadline = item.holdExpiresAt === null ? null : new Date(item.holdExpiresAt)
    return (
        <>
            {state === 'pendingPayment' && deadline !== null && (
                <p className="text-muted-foreground">
                    {labels.status.details.holdUntil.replace(
                        '{time}',
                        `${formatDateTime(deadline, locale, timezone)} · ${formatTimezoneLabel(timezone, deadline, locale)}`,
                    )}
                </p>
            )}
            {item.cancellation && (
                <details className={typographyPresetVariants({ preset: 'body' })}>
                    <summary className="cursor-pointer rounded-sm py-1 font-bold">
                        {labels.cabinet.cancellationSnapshot.detailsTitle}
                    </summary>
                    <CancellationSnapshot
                        showHeading={false}
                        cancellation={item.cancellation}
                        locale={locale}
                        compact
                    />
                </details>
            )}
        </>
    )
}

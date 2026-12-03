import type {
    CancellationFinancial,
    CancellationPayment,
    MyRegistrationGroupSeat,
    MyRegistrationItem,
} from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'
import type { RegistrationState } from '#/modules/registration/registration-status'

import { Badge } from '@repo/core/badge'
import { Card } from '@repo/core/card'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { registrationLabel, registrationTones } from '#/modules/registration/registration-status'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { CabinetActions } from '@/[locale]/(private)/cabinet/_components/cabinet-actions'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'
import { CabinetCancellationSnapshot } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-snapshot'
import { CabinetEvent } from '@/[locale]/(private)/cabinet/_components/cabinet-event'
import { CabinetGroupLink } from '@/[locale]/(private)/cabinet/_components/cabinet-group-link'

const seatStates: Record<MyRegistrationItem['status'], RegistrationState> = {
    pending_payment: 'pendingPayment',
    confirmed: 'confirmed',
    expired: 'expired',
    cancelled: 'cancelled',
}

function StatePanel({ children, title }: { children: ReactNode; title: string }) {
    return (
        <section aria-label={title} className="min-w-0">
            <Card className="h-full gap-3 p-5 wrap-anywhere">
                <h3 className="font-display text-xl">{title}</h3>
                {children}
            </Card>
        </section>
    )
}

function PlacePayment({
    item,
    locale,
}: {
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
        <StatePanel title={labels.status.payment}>
            {payments.length === 0 ? (
                <p>{emptyLabel}</p>
            ) : (
                <ul className="grid gap-3">
                    {payments.map((payment) => (
                        <li key={payment.paymentId} className="grid gap-2">
                            <p>{statuses[payment.status]}</p>
                            <p className="text-sm text-muted-foreground">
                                {eventPrice(payment, locale)}
                            </p>
                            {payment.reviewStatus === 'open' && !reconciling ? (
                                <p className="text-sm text-muted-foreground">
                                    {text.reconciliation}
                                </p>
                            ) : null}
                        </li>
                    ))}
                </ul>
            )}
            {payments.length > 0 ? (
                <p className="text-sm text-muted-foreground">{text.paymentShare}</p>
            ) : null}
            {reconciling ? (
                <p className="text-sm text-muted-foreground">{text.reconciliation}</p>
            ) : null}
        </StatePanel>
    )
}

function PlaceRefund({
    item,
    locale,
}: {
    item: MyRegistrationGroupSeat | MyRegistrationItem
    locale: Locale
}) {
    const labels = getMessages(locale)
    const text = labels.cabinet.place
    const statuses: Record<CancellationFinancial['status'], string> = {
        not_required: text.refundNotRequired,
        awaiting_reconciliation: text.reconciliation,
        no_refund: labels.status.states.paymentNoRefund,
        refund_pending: labels.status.states.paymentRefundPending,
        refunded: labels.status.states.paymentRefunded,
        refund_failed: text.refundFailed,
    }
    const refunds = item.refund ?? []
    const operationStatuses = {
        reserved: labels.status.states.paymentRefundPending,
        uncertain: labels.status.states.paymentRefundPending,
        succeeded: labels.status.states.paymentRefunded,
        failed: text.refundFailed,
    }
    const financialLabel = item.financial === null ? undefined : statuses[item.financial.status]
    const showFinancialLabel =
        financialLabel !== undefined &&
        (refunds.length === 0 ||
            refunds.some((refund) => operationStatuses[refund.status] !== financialLabel))

    return (
        <StatePanel title={text.refund}>
            {showFinancialLabel ? <p>{financialLabel}</p> : null}
            {refunds.length === 0 && item.financial === null ? <p>{text.refundUnknown}</p> : null}
            {refunds.length > 0 ? (
                <>
                    <ul className="grid gap-3">
                        {refunds.map((refund) => (
                            <li key={refund.refundId} className="grid gap-2">
                                <p>{operationStatuses[refund.status]}</p>
                                <p className="text-sm text-muted-foreground">
                                    {eventPrice(refund, locale)}
                                </p>
                            </li>
                        ))}
                    </ul>
                    <p className="text-sm text-muted-foreground">{text.refundPayer}</p>
                </>
            ) : null}
        </StatePanel>
    )
}

export function CabinetPlace({
    item,
    locale,
    onAccepted,
}: {
    item: MyRegistrationItem
    locale: Locale
    onAccepted?: () => void
}) {
    return (
        <div className="grid min-w-0 gap-6 wrap-anywhere">
            <CabinetEvent item={item} locale={locale} />
            {item.isGroupAuthor ? (
                <CabinetGroupLink groupId={item.groupId} locale={locale} />
            ) : null}
            <CabinetSeatDetails item={item} locale={locale} timezone={item.event.timezone} />
            <CabinetActions
                actions={item.actions}
                isGroupAuthor={item.isGroupAuthor}
                locale={locale}
            />
            <CabinetCancellation
                registrationId={item.registrationId}
                locale={locale}
                allowed={item.actions.cancel.allowed}
                onAccepted={onAccepted}
            />
        </div>
    )
}

export function CabinetSeatDetails({
    item,
    locale,
    timezone,
}: {
    item: MyRegistrationGroupSeat | MyRegistrationItem
    locale: Locale
    timezone: string
}) {
    const labels = getMessages(locale)
    const state = seatStates[item.status]
    const holdUntil = item.holdExpiresAt === null ? null : new Date(item.holdExpiresAt)

    return (
        <div className="grid min-w-0 gap-6 wrap-anywhere">
            <Card className="gap-4 p-5">
                <dl className="grid gap-4">
                    <div className="grid gap-1">
                        <dt className="text-sm text-muted-foreground">
                            {labels.cabinet.place.participant}
                        </dt>
                        <dd>{item.participant.name}</dd>
                        <dd>{item.participant.email}</dd>
                    </div>
                    <div className="grid gap-1">
                        <dt className="text-sm text-muted-foreground">
                            {labels.cabinet.place.price}
                        </dt>
                        <dd>{eventPrice(item, locale)}</dd>
                    </div>
                </dl>
            </Card>
            <div className={`
                grid gap-4
                md:grid-cols-3
            `}>
                <StatePanel title={labels.status.place}>
                    <Badge
                        variant={registrationTones[state]}
                        className="justify-self-start whitespace-normal"
                    >
                        {registrationLabel(state, labels.status.states)}
                    </Badge>
                    {item.cancellation !== null ? (
                        <CabinetCancellationSnapshot
                            cancellation={item.cancellation}
                            locale={locale}
                        />
                    ) : null}
                    {state === 'expired' ? (
                        <p className="text-sm text-muted-foreground">
                            {labels.status.details.expiredText}
                        </p>
                    ) : null}
                    {holdUntil !== null && state === 'pendingPayment' ? (
                        <p className="text-sm text-muted-foreground">
                            {labels.status.details.holdUntil.replace(
                                '{time}',
                                `${formatDateTime(holdUntil, locale, timezone)} · ${formatTimezoneLabel(timezone, holdUntil, locale)}`,
                            )}
                        </p>
                    ) : null}
                </StatePanel>
                <PlacePayment item={item} locale={locale} />
                <PlaceRefund item={item} locale={locale} />
            </div>
        </div>
    )
}

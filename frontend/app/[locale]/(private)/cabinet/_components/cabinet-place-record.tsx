import type { MyRegistrationItem } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { Badge } from '@repo/core/badge'
import { buttonVariants } from '@repo/core/button'
import { cn } from '@repo/core/cn'
import { ArrowLeft } from 'lucide-react'
import Link from 'next/link'

import { PlaceStatus } from '#/components/eventhub/place-status'
import {
    RegistrationRecordDetails,
    RegistrationRecordHeader,
} from '#/components/eventhub/registration-record'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { cabinetEventFields } from '#/modules/cabinet/event-fields'
import { eventPrice } from '#/modules/events/price'
import { financialStatusLabel, seatStates } from '#/modules/registration/registration-status'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { CabinetActions } from '@/[locale]/(private)/cabinet/_components/cabinet-actions'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'
import { CabinetCancellationSnapshot } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-snapshot'
import { CabinetReschedule } from '@/[locale]/(private)/cabinet/_components/cabinet-reschedule'

export function CabinetPlaceHeader({ locale }: { locale: Locale }) {
    const labels = getMessages(locale).cabinet
    return (
        <RegistrationRecordHeader
            title={labels.registration}
            back={<CabinetPlaceBack locale={locale} />}
        />
    )
}

export function CabinetPlaceBack({ locale }: { locale: Locale }) {
    return (
        <Link href={localizedPath('/cabinet', locale)} prefetch={false} className={`
            inline-flex min-h-11 w-fit items-center gap-2 text-sm font-bold text-muted-foreground
            hover:text-foreground
        `}>
            <ArrowLeft aria-hidden="true" className="size-4" />
            {getMessages(locale).cabinet.title}
        </Link>
    )
}

export function CabinetPlaceRecord({
    paymentNotice,
    financialDetails,
    item,
    locale,
    onAccepted,
}: {
    paymentNotice?: ReactNode
    financialDetails?: ReactNode
    item: MyRegistrationItem
    locale: Locale
    onAccepted?: () => void
}) {
    const labels = getMessages(locale)
    const text = labels.cabinet.placeRecord
    const { event } = item
    const state = seatStates[item.status]
    const paid = BigInt(item.amountMinor) > 0n
    const canPay = item.isGroupAuthor && item.actions.pay?.allowed === true
    const financial = placeFinancialLabel(item, locale)
    const fields = placeFields(item, locale)
    const actionMessages = placeActionMessages(item, locale)
    return (
        <div className="grid min-w-0 gap-5 wrap-anywhere">
            <RegistrationRecordHeader
                back={<CabinetPlaceBack locale={locale} />}
                title={event.title}
                identity={
                    <>
                        <span>{item.participant.name}</span>
                        {' · '}
                        <span>{item.participant.email}</span>
                    </>
                }
                action={
                    <div className={`
                        flex w-full flex-wrap gap-3
                        sm:w-auto
                    `}>
                        {canPay ? (
                            <CabinetActions
                                actions={item.actions}
                                locale={locale}
                                isGroupAuthor
                                paymentOnly
                                showAmount
                            />
                        ) : null}
                        <CabinetCancellation
                            registrationId={item.registrationId}
                            locale={locale}
                            allowed={item.actions.cancel.allowed}
                            triggerProps={{ variant: 'destructive', className: 'w-full sm:w-auto' }}
                            onAccepted={onAccepted}
                        />
                    </div>
                }
                statuses={
                    <>
                        <section aria-label={labels.status.place} className="grid gap-2">
                            <PlaceStatus state={state} locale={locale} />
                        </section>
                        {!paid && financialDetails == null ? (
                            <section aria-label={labels.status.payment}>
                                <Badge variant="outline">
                                    {labels.cabinet.place.paymentNotRequired}
                                </Badge>
                            </section>
                        ) : financial ? (
                            <section aria-label={text.financialStatus}>
                                <Badge variant={financial.positive ? 'success' : 'info'}>
                                    {financial.label}
                                </Badge>
                            </section>
                        ) : null}
                    </>
                }
            />
            {paymentNotice}
            <RegistrationRecordDetails title={text.details} fields={fields} compactFields>
                {state === 'pendingPayment' && item.holdExpiresAt !== null ? (
                    <p className="text-sm text-muted-foreground">
                        {labels.status.details.holdUntil.replace(
                            '{time}',
                            `${formatDateTime(new Date(item.holdExpiresAt), locale, event.timezone)} · ${formatTimezoneLabel(event.timezone, new Date(item.holdExpiresAt), locale)}`,
                        )}
                    </p>
                ) : null}
                {state === 'expired' ? (
                    <p className="text-sm text-muted-foreground">
                        {labels.status.details.expiredText}
                    </p>
                ) : null}
                {actionMessages.length > 0 ? (
                    <section
                        aria-label={labels.cabinet.actions.title}
                        className="grid gap-2 text-sm text-muted-foreground"
                    >
                        {actionMessages.map((message) => (
                            <p key={message}>{message}</p>
                        ))}
                    </section>
                ) : null}
                <CabinetReschedule event={event} locale={locale} />
                {!event.published ? (
                    <div className="grid gap-1 text-sm">
                        <strong>{labels.event.unpublished}</strong>
                        <p className="text-muted-foreground">
                            {labels.cabinet.eventDetails.unpublishedText}
                        </p>
                    </div>
                ) : null}
                <div className="flex flex-wrap gap-3 border-t border-border pt-4">
                    <Link
                        href={localizedPath(`/events/${encodeURIComponent(item.eventId)}`, locale)}
                        prefetch={false}
                        className={cn(buttonVariants({ variant: 'outline' }), 'whitespace-normal')}
                    >
                        {labels.cabinet.openEvent}
                    </Link>
                </div>
            </RegistrationRecordDetails>
            {financialDetails != null || item.cancellation ? (
                <RegistrationRecordDetails title={labels.cabinet.paymentsAndRefunds} fields={[]}>
                    <div className="grid w-full max-w-2xl gap-4">
                        {financialDetails}
                        {item.cancellation && (
                            <CabinetCancellationSnapshot
                                cancellation={item.cancellation}
                                locale={locale}
                            />
                        )}
                    </div>
                </RegistrationRecordDetails>
            ) : null}
        </div>
    )
}

function placeActionMessages(item: MyRegistrationItem, locale: Locale) {
    const labels = getMessages(locale).cabinet.actions
    const { pay } = item.actions
    const messages: string[] = []
    const paymentReason = pay?.reason ?? 'unavailable'
    const paymentReasonIsVisible =
        (paymentReason === 'free' && BigInt(item.amountMinor) === 0n) ||
        (paymentReason === 'hold_expired' && item.status === 'expired') ||
        (paymentReason === 'no_pending_seats' && item.status !== 'pending_payment') ||
        (paymentReason === 'payment_already_accounted' &&
            item.payment?.some(
                (payment) => payment.accountedAt !== null && payment.status === 'succeeded',
            ))

    if (item.isGroupAuthor && pay?.allowed === false && !paymentReasonIsVisible) {
        messages.push(labels.payReasons[paymentReason] ?? labels.payReasons.unavailable)
    }

    if (!item.actions.cancel.allowed && item.status !== 'cancelled' && item.status !== 'expired') {
        messages.push(
            labels.cancelReasons[item.actions.cancel.reason ?? 'unavailable'] ??
                labels.cancelReasons.unavailable,
        )
    }
    return messages
}

function placeFields(item: MyRegistrationItem, locale: Locale) {
    const labels = getMessages(locale)
    const text = labels.cabinet.placeRecord
    const paid = BigInt(item.amountMinor) > 0n
    return [
        { label: labels.registration.groupId, value: item.groupId },
        ...cabinetEventFields(item.event, locale),
        { label: labels.cabinet.place.price, value: eventPrice(item, locale) },
        ...(paid
            ? [{ label: text.payer, value: item.isGroupAuthor ? text.payerSelf : text.payerAuthor }]
            : []),
    ]
}

function placeFinancialLabel(item: MyRegistrationItem, locale: Locale) {
    const labels = getMessages(locale)

    if (item.financial) {
        return {
            label: financialStatusLabel(item.financial.status, labels),
            positive:
                item.financial.status === 'refunded' || item.financial.status === 'not_required',
        }
    }

    if (item.payment?.some((payment) => payment.reviewStatus === 'open')) {
        return { label: labels.cabinet.place.reconciliation, positive: false }
    }

    const captured = item.payment?.some((payment) => payment.capturedAt !== null)
    const succeeded = item.payment?.some((payment) => payment.status === 'succeeded')

    if (captured || succeeded) {
        return { label: labels.status.states.paymentPaid, positive: true }
    }

    const processing = item.payment?.some(
        (payment) =>
            payment.reviewStatus === 'open' ||
            ['created', 'pending', 'succeeded', 'uncertain'].includes(payment.status),
    )
    return processing ? { label: labels.status.states.bookingProcessing, positive: false } : null
}

'use client'

import type {
    GroupPaymentStatusResponse,
    MyRegistrationEvent,
    MyRegistrationParticipant,
} from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { LockKeyhole, Mail } from 'lucide-react'
import Link from 'next/link'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'
import { seatStates } from '#/modules/registration/registration-status'
import { formatDateTime, getCalendarDateParts } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { checkoutCountdown } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-deadline'
import { isCheckoutCancelled } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-payment'
import { useCheckoutDeadline } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/use-checkout-deadline'

export type CheckoutSnapshot = Omit<GroupPaymentStatusResponse, 'seats'> & {
    awaitingReconciliation: boolean
    event?: MyRegistrationEvent
    payAllowed: boolean
    seats: (GroupPaymentStatusResponse['seats'][number] & {
        participant: MyRegistrationParticipant
    })[]
}

function checkoutPrice(
    value: Pick<GroupPaymentStatusResponse, 'amountMinor' | 'currency'>,
    locale: Locale,
) {
    if (BigInt(value.amountMinor) === 0n && value.currency !== null) {
        return new Intl.NumberFormat(locale, {
            style: 'currency',
            currency: value.currency,
            maximumFractionDigits: 0,
        }).format(0)
    }

    return eventPrice(value, locale)
}

export function Checkout({
    locale,
    onDeadline,
    onPay,
    paying = false,
    paymentBlocked,
    refreshing = false,
    snapshot,
}: {
    locale: Locale
    paying?: boolean
    paymentBlocked: boolean
    refreshing?: boolean
    snapshot: CheckoutSnapshot
    onDeadline: () => void
    onPay: () => void
}) {
    const labels = getMessages(locale)
    const allCancelled = isCheckoutCancelled(snapshot)
    const holdExpiresAt = allCancelled ? null : snapshot.holdExpiresAt
    const remainingSeconds = useCheckoutDeadline(holdExpiresAt, onDeadline)
    const emptyMessage = allCancelled ? labels.checkout.cancelled : labels.checkout.empty
    const paymentOpen =
        (paying || !paymentBlocked) &&
        !snapshot.awaitingReconciliation &&
        snapshot.seats.some((seat) => seat.effectiveStatus === 'pending_payment') &&
        remainingSeconds !== null &&
        remainingSeconds > 0
    const offer = paymentOpen ? snapshot.offer : null
    const canPay =
        paymentOpen &&
        snapshot.payAllowed &&
        BigInt(snapshot.amountMinor) > 0n &&
        snapshot.seats.some((seat) => seat.effectiveStatus === 'pending_payment')
    const previousRejected =
        snapshot.payment?.status === 'failed' || snapshot.payment?.status === 'expired'
    const startLabel = previousRejected ? labels.checkout.retryPayment : labels.cabinet.list.pay
    const seats = snapshot.seats.filter((seat) => seat.effectiveStatus !== 'cancelled')

    const { event } = snapshot
    const start = event && new Date(event.startsAt)
    const date = event && start && getCalendarDateParts(start, locale, event.timezone)
    const pending = seats.some((seat) => seat.effectiveStatus === 'pending_payment')
    const amount = checkoutPrice(snapshot, locale)

    return (
        <div className="grid min-w-0 gap-4 wrap-anywhere">
            {pending && remainingSeconds !== null && holdExpiresAt !== null && (
                <section aria-label={labels.checkout.deadline} className={`
                    flex items-center justify-between gap-4 rounded-md border border-warning/25
                    bg-warning-soft p-4 text-warning
                `}>
                    <div>
                        <strong>
                            {remainingSeconds > 0
                                ? labels.checkout.reserved
                                : labels.checkout.deadline}
                        </strong>
                        <p className="text-xs">
                            {labels.checkout.holdUntil.replace(
                                '{count}',
                                String(
                                    seats.filter(
                                        (seat) => seat.effectiveStatus === 'pending_payment',
                                    ).length,
                                ),
                            )}{' '}
                            <time dateTime={holdExpiresAt}>
                                {new Intl.DateTimeFormat(locale, {
                                    hour: '2-digit',
                                    minute: '2-digit',
                                    timeZone: event?.timezone,
                                    timeZoneName: 'short',
                                }).format(new Date(holdExpiresAt))}
                            </time>
                        </p>
                        {remainingSeconds === 0 && <p>{labels.checkout.deadlineReached}</p>}
                    </div>
                    <span
                        role="timer"
                        aria-label={labels.checkout.remaining}
                        aria-live="off"
                        className="font-mono text-2xl font-bold tabular-nums"
                    >
                        {checkoutCountdown(remainingSeconds)}
                    </span>
                </section>
            )}
            <Card className={`
                grid gap-4 p-4 shadow-sm
                sm:p-6
            `}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 className="text-lg font-bold">{labels.registration.summaryTitle}</h2>
                    {pending && remainingSeconds !== 0 && (
                        <PlaceStatus state="pendingPayment" locale={locale} />
                    )}
                </div>
                {event && start && date && (
                    <div className="flex items-start gap-3">
                        <div className={`
                            grid shrink-0 gap-1 rounded-sm bg-primary/10 p-2 text-center
                            text-primary
                        `}>
                            <span className="font-display text-2xl leading-none">
                                {date.day}
                            </span>
                            <span className="text-xs font-bold uppercase">{date.month}</span>
                        </div>
                        <div>
                            <strong>{event.title}</strong>
                            <p className="mt-1 text-xs text-muted-foreground">
                                <time dateTime={event.startsAt}>
                                    {formatDateTime(start, locale, event.timezone)} ·{' '}
                                    {formatTimezoneLabel(event.timezone, start, locale)}
                                </time>
                            </p>
                        </div>
                    </div>
                )}
                {seats.length === 0 && <p role="status">{emptyMessage}</p>}
                <ul aria-label={labels.checkout.participants} className="grid gap-3 text-sm">
                    {seats.map((seat) => (
                        <li
                            key={seat.registrationId}
                            className="flex items-baseline justify-between gap-4"
                        >
                            <span className="text-muted-foreground">
                                {seat.participant.name || seat.participant.email}
                                {seat.effectiveStatus !== 'pending_payment' && (
                                    <PlaceStatus
                                        state={seatStates[seat.effectiveStatus]}
                                        locale={locale}
                                        className="ms-2 align-middle"
                                    />
                                )}
                            </span>
                            <strong className="shrink-0">{checkoutPrice(seat, locale)}</strong>
                        </li>
                    ))}
                </ul>
                <div className="flex justify-between border-t border-border pt-3 text-sm">
                    <span>{labels.registration.total}</span>
                    <strong>{amount}</strong>
                </div>
                {canPay && (
                    <div className="grid gap-3 border-t border-border pt-5">
                        <p className="text-sm text-muted-foreground">{labels.checkout.holdNote}</p>
                        <Button
                            type="button"
                            size="lg"
                            loading={paying}
                            disabled={refreshing}
                            onClick={onPay}
                        >
                            {offer !== null ? labels.checkout.continuePayment : startLabel} ·{' '}
                            {amount}
                        </Button>
                        <p className={`
                            flex items-center justify-center gap-2 text-xs text-muted-foreground
                        `}>
                            <LockKeyhole className="size-4" aria-hidden="true" />
                            {labels.checkout.secure}
                        </p>
                    </div>
                )}
            </Card>
            <p className={`
                flex gap-3 rounded-md border border-border bg-card p-4 text-sm text-muted-foreground
            `}>
                <Mail aria-hidden="true" className="size-5 shrink-0" />
                {labels.checkout.mailNote}
            </p>
            <Link
                className="w-fit text-sm text-muted-foreground underline"
                href={localizedPath(
                    `/cabinet/event-registrations/${encodeURIComponent(snapshot.groupId)}`,
                    locale,
                )}
                prefetch={false}
            >
                {labels.registration.openApplication}
            </Link>
        </div>
    )
}

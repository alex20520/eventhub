'use client'

import type {
    GroupPaymentStatusResponse,
    MyRegistrationEvent,
    MyRegistrationParticipant,
} from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Card, CardContent } from '@repo/core/card'
import { TypographyPreset } from '@repo/core/typography'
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
        <TypographyPreset as="div" preset="body" className="grid min-w-0 gap-4 wrap-anywhere">
            {pending && remainingSeconds !== null && holdExpiresAt !== null && (
                <section aria-label={labels.checkout.deadline} className={`
                    flex flex-wrap items-center justify-between gap-4 rounded-md border
                    border-warning/25 bg-warning-soft p-4 text-warning
                `}>
                    <div>
                        <TypographyPreset as="strong" preset="label">
                            {remainingSeconds > 0
                                ? labels.checkout.reserved
                                : labels.checkout.deadline}
                        </TypographyPreset>
                        <p>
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
                                    timeZone: event?.timezone ?? 'UTC',
                                }).format(new Date(holdExpiresAt))}{' '}
                                {formatTimezoneLabel(event?.timezone ?? 'UTC', new Date(holdExpiresAt), locale)}
                            </time>
                        </p>
                        {remainingSeconds === 0 && <p>{labels.checkout.deadlineReached}</p>}
                    </div>
                    <TypographyPreset
                        as="span"
                        preset="technical-value"
                        role="timer"
                        aria-label={labels.checkout.remaining}
                        aria-live="off"
                        className="font-bold tabular-nums"
                    >
                        {checkoutCountdown(remainingSeconds)}
                    </TypographyPreset>
                </section>
            )}
            <Card className="shadow-sm">
                <CardContent className="grid">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <TypographyPreset as="h2" preset="section-title">
                            {labels.registration.summaryTitle}
                        </TypographyPreset>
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
                            <div className="min-w-0">
                                <TypographyPreset as="strong" preset="label">
                                    {event.title}
                                </TypographyPreset>
                                <p className="mt-1 text-muted-foreground">
                                    <time dateTime={event.startsAt}>
                                        {formatDateTime(start, locale, event.timezone)} ·{' '}
                                        {formatTimezoneLabel(event.timezone, start, locale)}
                                    </time>
                                </p>
                            </div>
                        </div>
                    )}
                    {seats.length === 0 && <p role="status">{emptyMessage}</p>}
                    <ul aria-label={labels.checkout.participants} className="grid gap-3">
                        {seats.map((seat) => (
                            <li key={seat.registrationId} className={`
                                flex flex-wrap items-baseline justify-between gap-x-4 gap-y-2
                            `}>
                                <span className="min-w-0 text-muted-foreground">
                                    {seat.participant.name || seat.participant.email}
                                    {seat.effectiveStatus !== 'pending_payment' && (
                                        <PlaceStatus
                                            state={seatStates[seat.effectiveStatus]}
                                            locale={locale}
                                            className="ms-2 align-middle"
                                        />
                                    )}
                                </span>
                                <TypographyPreset as="strong" preset="label">
                                    {checkoutPrice(seat, locale)}
                                </TypographyPreset>
                            </li>
                        ))}
                    </ul>
                    <div className="flex flex-wrap justify-between gap-4 border-t border-border pt-4">
                        <span>{labels.registration.total}</span>
                        <TypographyPreset as="strong" preset="label">
                            {amount}
                        </TypographyPreset>
                    </div>
                    {canPay && (
                        <div className="grid gap-3 border-t border-border pt-5">
                            <p className="text-muted-foreground">{labels.checkout.holdNote}</p>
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
                                flex items-center justify-center gap-2 text-muted-foreground
                            `}>
                                <LockKeyhole className="size-4 shrink-0" aria-hidden="true" />
                                {labels.checkout.secure}
                            </p>
                        </div>
                    )}
                </CardContent>
            </Card>
            <p className={`
                flex gap-3 rounded-md border border-border bg-card p-4 text-muted-foreground
            `}>
                <Mail aria-hidden="true" className="size-5 shrink-0" />
                {labels.checkout.mailNote}
            </p>
            <Link
                className="w-fit text-muted-foreground underline"
                href={localizedPath(
                    `/cabinet/event-registrations/${encodeURIComponent(snapshot.groupId)}`,
                    locale,
                )}
                prefetch={false}
            >
                {labels.registration.openApplication}
            </Link>
        </TypographyPreset>
    )
}

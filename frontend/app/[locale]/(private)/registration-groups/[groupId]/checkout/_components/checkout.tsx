'use client'

import type { GroupPaymentStatusResponse, MyRegistrationParticipant } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Card } from '@repo/core/card'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'
import { checkoutCountdown } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout-deadline'
import { isCheckoutCancelled } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout-payment'
import { useCheckoutDeadline } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/use-checkout-deadline'

export type CheckoutSnapshot = Omit<GroupPaymentStatusResponse, 'seats'> & {
    awaitingReconciliation: boolean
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
    paymentBlocked,
    snapshot,
}: {
    locale: Locale
    paymentBlocked: boolean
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
        !paymentBlocked &&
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
    const startLabel = previousRejected ? labels.checkout.retryPayment : labels.checkout.pay
    const seats = snapshot.seats.filter((seat) => seat.effectiveStatus !== 'cancelled')
    const statuses = {
        pending_payment: labels.registration.pendingPayment,
        confirmed: labels.registration.confirmed,
        expired: labels.registration.reservationExpired,
        cancelled: labels.registration.cancelled,
    }

    return (
        <div className="grid min-w-0 gap-6 wrap-anywhere">
            <p>
                {labels.registration.groupId}: <code>{snapshot.groupId}</code>
            </p>
            <section aria-labelledby="checkout-participants" className="grid min-w-0 gap-4">
                <h2 id="checkout-participants" className="font-display text-2xl">
                    {labels.checkout.participants}
                </h2>
                {seats.length === 0 ? <p role="status">{emptyMessage}</p> : null}
                <ul className="grid min-w-0 gap-4">
                    {seats.map((seat) => (
                        <li key={seat.registrationId} className="min-w-0">
                            <Card className="gap-3 p-5">
                                <h3 className="font-display text-xl">{seat.participant.name}</h3>
                                <p>{seat.participant.email}</p>
                                <dl className="grid gap-2">
                                    <div>
                                        <dt className="text-sm text-muted-foreground">
                                            {labels.checkout.seatPrice}
                                        </dt>
                                        <dd>{checkoutPrice(seat, locale)}</dd>
                                    </div>
                                    <div>
                                        <dt className="text-sm text-muted-foreground">
                                            {labels.registration.seatStatus}
                                        </dt>
                                        <dd>{statuses[seat.effectiveStatus]}</dd>
                                    </div>
                                </dl>
                            </Card>
                        </li>
                    ))}
                </ul>
            </section>
            <Card className="gap-3 p-5">
                <dl className="grid gap-3">
                    <div>
                        <dt>{labels.checkout.total}</dt>
                        <dd className="font-display text-2xl">{checkoutPrice(snapshot, locale)}</dd>
                    </div>
                    {snapshot.currency !== null ? (
                        <div>
                            <dt className="text-sm text-muted-foreground">
                                {labels.checkout.currency}
                            </dt>
                            <dd>{snapshot.currency}</dd>
                        </div>
                    ) : null}
                </dl>
                <p className="text-sm text-muted-foreground">{labels.checkout.snapshotHint}</p>
            </Card>
            {remainingSeconds === null || holdExpiresAt === null ? null : (
                <section aria-label={labels.checkout.deadline} className="grid gap-2">
                    <p>
                        {labels.checkout.remaining}:{' '}
                        <span role="timer" aria-label={labels.checkout.remaining} aria-live="off">
                            {checkoutCountdown(remainingSeconds)}
                        </span>
                    </p>
                    <time dateTime={holdExpiresAt}>
                        {new Intl.DateTimeFormat(locale, {
                            dateStyle: 'medium',
                            timeStyle: 'long',
                        }).format(new Date(holdExpiresAt))}
                    </time>
                    {remainingSeconds === 0 ? <p>{labels.checkout.deadlineReached}</p> : null}
                </section>
            )}
            {canPay ? (
                <Button type="button" className="w-fit" onClick={onPay}>
                    {offer !== null ? labels.checkout.continuePayment : startLabel}
                </Button>
            ) : null}
            <Link
                className="w-fit text-primary underline"
                href={localizedPath(
                    `/cabinet/registration-groups/${encodeURIComponent(snapshot.groupId)}`,
                    locale,
                )}
                prefetch={false}
            >
                {labels.registration.openApplication}
            </Link>
        </div>
    )
}

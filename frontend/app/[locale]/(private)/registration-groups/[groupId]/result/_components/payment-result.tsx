import type { Locale } from '#/i18n/messages'
import type { PaymentResultSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-read'

import { buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'

export function PaymentResult({
    locale,
    snapshot,
}: {
    locale: Locale
    snapshot: PaymentResultSnapshot
}) {
    const labels = getMessages(locale)
    const statuses = {
        pending_payment: labels.registration.pendingPayment,
        confirmed: labels.registration.confirmed,
        expired: labels.registration.reservationExpired,
        cancelled: labels.registration.cancelled,
    }
    const groupPath = `/registration-groups/${encodeURIComponent(snapshot.groupId)}`
    const confirmed = snapshot.seats.some((seat) => seat.effectiveStatus === 'confirmed')
    const expired = snapshot.seats.some((seat) => seat.effectiveStatus === 'expired')
    const showCheckout = snapshot.seats.some(
        (seat) => seat.effectiveStatus === 'pending_payment' && BigInt(seat.amountMinor) > 0n,
    )

    return (
        <div className="grid min-w-0 gap-4 wrap-anywhere">
            <p>
                {labels.registration.groupId}: <code>{snapshot.groupId}</code>
            </p>
            {expired ? <p>{labels.paymentResult.expiredHint}</p> : null}
            <section aria-label={labels.registration.seatStatus} className="grid min-w-0 gap-4">
                <h2 className="font-display text-2xl">{labels.registration.seatStatus}</h2>
                <ul className="grid min-w-0 gap-4">
                    {snapshot.seats.map((seat) => (
                        <li key={seat.registrationId}>
                            <Card className="gap-2 p-5">
                                <h3 className="font-display text-xl">{seat.participant.name}</h3>
                                <p>{seat.participant.email}</p>
                                <p>
                                    {labels.registration.seatId}: <code>{seat.registrationId}</code>
                                </p>
                                <p>{statuses[seat.effectiveStatus]}</p>
                                <p>{eventPrice(seat, locale)}</p>
                            </Card>
                        </li>
                    ))}
                </ul>
            </section>
            <ResultPayment snapshot={snapshot} locale={locale} />
            {confirmed ? <p>{labels.paymentResult.emailHint}</p> : null}
            {showCheckout ? (
                <Link
                    href={localizedPath(`${groupPath}/checkout`, locale)}
                    prefetch={false}
                    className={buttonVariants({
                        variant: 'outline',
                        className: 'justify-self-start whitespace-normal',
                    })}
                >
                    {labels.paymentResult.openCheckout}
                </Link>
            ) : null}
            <Link
                href={localizedPath(`/cabinet${groupPath}`, locale)}
                prefetch={false}
                className={buttonVariants({
                    variant: 'outline',
                    className: 'justify-self-start whitespace-normal',
                })}
            >
                {labels.registration.openApplication}
            </Link>
        </div>
    )
}

function ResultPayment({ locale, snapshot }: { locale: Locale; snapshot: PaymentResultSnapshot }) {
    const labels = getMessages(locale)
    const text = labels.paymentResult
    const { payment } = snapshot
    const statuses = {
        created: text.paymentCreated,
        uncertain: text.paymentUncertain,
        pending: text.paymentPending,
        succeeded: text.paymentSucceeded,
        failed: text.paymentFailed,
        expired: text.paymentExpired,
    }
    const free =
        snapshot.currency === null &&
        snapshot.seats.every((seat) => BigInt(seat.amountMinor) === 0n)
    const applying =
        payment?.accountedAt === null &&
        (payment.status === 'succeeded' || payment.signedSuccessReceivedAt !== null)
    const processingSignedSuccess = applying && payment?.status !== 'succeeded'

    return (
        <section aria-label={labels.status.payment} className="grid min-w-0 gap-4">
            <h2 className="font-display text-2xl">{labels.status.payment}</h2>
            <Card className="gap-2 p-5">
                {payment === null ? (
                    <p>{free ? labels.cabinet.place.paymentNotRequired : text.paymentMissing}</p>
                ) : (
                    <>
                        <p>
                            {text.paymentId}: <code>{payment.paymentId}</code>
                        </p>
                        <p>
                            {processingSignedSuccess
                                ? text.paymentApplying
                                : statuses[payment.status]}
                        </p>
                        <p>{eventPrice(payment, locale)}</p>
                        {applying && !processingSignedSuccess ? (
                            <p>{text.paymentApplying}</p>
                        ) : null}
                        {payment.accountedAt !== null ? <p>{text.paymentAccounted}</p> : null}
                        {payment.reviewStatus === 'open' ? (
                            <p>{labels.cabinet.place.reconciliation}</p>
                        ) : null}
                        <ResultRefundPending payment={payment} locale={locale} />
                    </>
                )}
            </Card>
        </section>
    )
}

function ResultRefundPending({
    locale,
    payment,
}: {
    locale: Locale
    payment: NonNullable<PaymentResultSnapshot['payment']>
}) {
    const pending =
        payment.reviewStatus === 'refund_pending' || BigInt(payment.pendingRefundAmountMinor) > 0n

    return pending ? <p>{getMessages(locale).paymentResult.refundPending}</p> : null
}

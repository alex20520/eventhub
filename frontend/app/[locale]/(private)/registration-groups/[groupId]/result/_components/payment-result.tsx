import type { Locale } from '#/i18n/messages'
import type { PaymentResultSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-read'

import { Card } from '@repo/core/card'

import { getMessages } from '#/i18n/messages'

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
    return (
        <div className="grid min-w-0 gap-4 wrap-anywhere">
            <p>
                {labels.registration.groupId}: <code>{snapshot.groupId}</code>
            </p>
            <section aria-label={labels.registration.seatStatus} className="grid min-w-0 gap-4">
                <h2 className="font-display text-2xl">{labels.registration.seatStatus}</h2>
                <ul className="grid min-w-0 gap-4">
                    {snapshot.seats.map((seat) => (
                        <li key={seat.registrationId}>
                            <Card className="gap-2 p-5">
                                <p>
                                    {labels.registration.seatId}: <code>{seat.registrationId}</code>
                                </p>
                                <p>{statuses[seat.effectiveStatus]}</p>
                            </Card>
                        </li>
                    ))}
                </ul>
            </section>
        </div>
    )
}

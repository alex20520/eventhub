import type { MyRegistrationGroup } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { RegistrationRecordDetails } from '#/components/eventhub/registration-record'
import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { financialStatusLabel } from '#/modules/registration/registration-status'

export function GroupFinances({ group, locale }: { group: MyRegistrationGroup; locale: Locale }) {
    const labels = getMessages(locale)
    const text = labels.cabinet.place
    const paymentLabels = {
        created: labels.status.states.bookingProcessing,
        pending: labels.status.states.bookingProcessing,
        uncertain: labels.status.states.bookingProcessing,
        succeeded: labels.status.states.paymentPaid,
        failed: text.paymentFailed,
        expired: text.paymentExpired,
    }
    const refundLabels = {
        reserved: labels.status.states.paymentRefundPending,
        uncertain: labels.status.states.paymentRefundPending,
        succeeded: labels.status.states.paymentRefunded,
        failed: text.refundFailed,
    }
    const totals = new Map<string, { amountMinor: bigint; currency: string; label: string }>()
    const notes = new Set<string>()

    function addShare(
        id: string,
        label: string,
        share: { amountMinor: number | string; currency: string },
    ) {
        const key = [id, label, share.currency].join('/')
        const previous = totals.get(key)?.amountMinor ?? 0n
        totals.set(key, {
            label,
            currency: share.currency,
            amountMinor: previous + BigInt(share.amountMinor),
        })
    }

    function collectSeatFinances(seat: MyRegistrationGroup['seats'][number]) {
        for (const payment of seat.payment ?? []) {
            addShare(payment.paymentId, paymentLabels[payment.status], payment)

            if (payment.reviewStatus === 'open') {
                notes.add(text.reconciliation)
            }
        }

        for (const refund of seat.refund ?? []) {
            addShare(refund.refundId, refundLabels[refund.status], refund)
        }

        if (seat.financial && seat.financial.status !== 'not_required') {
            const status = financialStatusLabel(seat.financial.status, labels)

            if (!seat.refund?.some((refund) => refundLabels[refund.status] === status)) {
                notes.add(status)
            }
        }
    }

    for (const seat of group.seats) {
        collectSeatFinances(seat)
    }

    const fields = Array.from(totals, ([key, entry]) => ({
        key,
        label: entry.label,
        value: eventPrice(
            { amountMinor: entry.amountMinor.toString(), currency: entry.currency },
            locale,
        ),
    }))

    if (fields.length === 0 && notes.size === 0) {
        notes.add(
            group.seats.every((seat) => BigInt(seat.amountMinor) === 0n)
                ? text.paymentNotRequired
                : text.paymentUnknown,
        )
    }

    return (
        <RegistrationRecordDetails title={labels.cabinet.paymentsAndRefunds} fields={fields}>
            {Array.from(notes, (note) => (
                <p key={note} className="text-sm text-muted-foreground">
                    {note}
                </p>
            ))}
        </RegistrationRecordDetails>
    )
}

import type { GroupPaymentStatusResponse, MyRegistrationGroupSeat } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zGroupPaymentStatusResponse, zMyRegistrationGroupResponse } from '@repo/api/schemas'

export type PaymentResultSnapshot = Omit<GroupPaymentStatusResponse, 'seats'> & {
    seats: (GroupPaymentStatusResponse['seats'][number] &
        Pick<MyRegistrationGroupSeat, 'participant' | 'refund'>)[]
}

export async function readPaymentResult(
    groupId: string,
    locale: Locale,
    read: (url: string) => Promise<Response | null>,
): Promise<PaymentResultSnapshot | null> {
    const first = await readSnapshot(groupId, locale, read)
    if (refundOperationsFitPayment(first)) {
        return first
    }

    // Между двумя GET шлюз мог подтвердить возврат. Повторяем обе проекции один раз.
    const refreshed = await readSnapshot(groupId, locale, read)
    if (!refundOperationsFitPayment(refreshed)) {
        throw new Error('payment_result_refund_mismatch')
    }
    return refreshed
}

function refundOperationsFitPayment(snapshot: PaymentResultSnapshot | null) {
    const payment = snapshot?.payment
    if (!snapshot || !payment) {
        return true
    }

    // Видимые операции могут составлять лишь часть общей суммы платежа.
    const seen = new Set<string>()
    let pending = 0n
    let completed = 0n
    for (const seat of snapshot.seats) {
        for (const refund of seat.refund ?? []) {
            if (refund.paymentId !== payment.paymentId || seen.has(refund.refundId)) {
                continue
            }
            seen.add(refund.refundId)
            if (refund.status === 'reserved' || refund.status === 'uncertain') {
                pending += BigInt(refund.amountMinor)
            } else if (refund.status === 'succeeded') {
                completed += BigInt(refund.amountMinor)
            }
        }
    }

    return (
        pending <= BigInt(payment.pendingRefundAmountMinor) &&
        completed <= BigInt(payment.refundedAmountMinor)
    )
}

async function readSnapshot(
    groupId: string,
    locale: Locale,
    read: (url: string) => Promise<Response | null>,
): Promise<PaymentResultSnapshot | null> {
    const path = `/api/participant/registration-groups/${encodeURIComponent(groupId)}`
    const groupResponse = await read(`${path}?${new URLSearchParams({ locale })}`)

    if (groupResponse?.status === 404) {
        return null
    }

    if (groupResponse?.status !== 200) {
        throw new Error('payment_result_group_read_failed')
    }

    const { group } = zMyRegistrationGroupResponse.parse(await groupResponse.json())

    if (group.groupId !== groupId) {
        throw new Error('payment_result_resource_mismatch')
    }

    if (!group.isGroupAuthor) {
        return null
    }

    // Общая граница сессии допускает одну защищённую операцию за раз.
    const statusResponse = await read(`${path}/payment-status`)

    if (statusResponse?.status === 404) {
        return null
    }

    if (statusResponse?.status !== 200) {
        throw new Error('payment_result_read_failed')
    }

    const snapshot = zGroupPaymentStatusResponse.parse(await statusResponse.json())

    if (snapshot.groupId !== groupId || group.eventId !== snapshot.eventId) {
        throw new Error('payment_result_resource_mismatch')
    }

    const groupSeats = new Map(group.seats.map((seat) => [seat.registrationId, seat]))
    const seats = snapshot.seats.map((seat) => {
        const groupSeat = groupSeats.get(seat.registrationId)

        if (groupSeat === undefined) {
            throw new Error('payment_result_participant_missing')
        }

        return { ...seat, participant: groupSeat.participant, refund: groupSeat.refund }
    })

    return { ...snapshot, seats }
}

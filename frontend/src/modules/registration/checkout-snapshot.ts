import type { GroupPaymentStatusResponse, MyRegistrationGroup } from '@repo/api'

import {
    zGroupPaymentStatusResponse,
    zGroupPaymentStatusSeat,
    zMyRegistrationEvent,
    zMyRegistrationParticipant,
} from '@repo/api/schemas'
import { z } from 'zod'

export const checkoutSnapshotSchema = zGroupPaymentStatusResponse.extend({
    event: zMyRegistrationEvent,
    seats: z
        .array(zGroupPaymentStatusSeat.extend({ participant: zMyRegistrationParticipant }))
        .max(5),
    payAllowed: z.boolean(),
    awaitingReconciliation: z.boolean(),
})

export function assembleCheckoutSnapshot(
    groupId: string,
    group: MyRegistrationGroup,
    snapshot: GroupPaymentStatusResponse,
) {
    if (
        group.groupId !== groupId ||
        snapshot.groupId !== groupId ||
        group.eventId !== snapshot.eventId
    ) {
        throw new Error('checkout_resource_mismatch')
    }

    const participants = new Map(group.seats.map((seat) => [seat.registrationId, seat.participant]))
    const seats = snapshot.seats.map((seat) => {
        const participant = participants.get(seat.registrationId)

        if (participant === undefined) {
            throw new Error('checkout_participant_missing')
        }

        return { ...seat, participant }
    })

    const payAllowed =
        snapshot.payment?.accountedAt == null &&
        group.isGroupAuthor &&
        group.seats.some(
            (seat) =>
                seat.actions.pay?.allowed &&
                seat.actions.pay.paymentVersion === snapshot.paymentVersion,
        )
    const { payment } = snapshot
    const awaitingReconciliation =
        payment?.status === 'created' ||
        payment?.status === 'uncertain' ||
        (payment?.accountedAt === null &&
            (payment.status === 'succeeded' || payment.signedSuccessReceivedAt !== null)) ||
        group.seats.some(
            (seat) =>
                seat.actions.pay?.paymentVersion === snapshot.paymentVersion &&
                seat.actions.pay.reason === 'awaiting_reconciliation',
        )
    return {
        ...snapshot,
        event: group.event,
        seats,
        payAllowed,
        awaitingReconciliation,
    }
}

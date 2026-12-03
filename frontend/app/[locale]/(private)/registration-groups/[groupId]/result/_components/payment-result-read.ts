import type { GroupPaymentStatusResponse, MyRegistrationParticipant } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { zGroupPaymentStatusResponse, zMyRegistrationGroupResponse } from '@repo/api/schemas'

export type PaymentResultSnapshot = Omit<GroupPaymentStatusResponse, 'seats'> & {
    seats: (GroupPaymentStatusResponse['seats'][number] & {
        participant: MyRegistrationParticipant
    })[]
}

export async function readPaymentResult(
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

    const participants = new Map(group.seats.map((seat) => [seat.registrationId, seat.participant]))
    const seats = snapshot.seats.map((seat) => {
        const participant = participants.get(seat.registrationId)

        if (participant === undefined) {
            throw new Error('payment_result_participant_missing')
        }

        return { ...seat, participant }
    })

    return { ...snapshot, seats }
}

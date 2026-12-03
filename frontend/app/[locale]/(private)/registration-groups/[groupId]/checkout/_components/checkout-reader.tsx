'use client'

import type { Locale } from '#/i18n/messages'
import type { CheckoutSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'

import { zGroupPaymentStatusResponse, zMyRegistrationGroupResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useRef, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { Checkout } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'
import { useCheckoutPayment } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/use-checkout-payment'

export function CheckoutReader({ groupId, locale }: { groupId: string; locale: Locale }) {
    const { ownerUserId } = useParticipantSession()

    return (
        <CheckoutReading
            key={`${ownerUserId}:${groupId}:${locale}`}
            groupId={groupId}
            locale={locale}
        />
    )
}

function CheckoutReading({ groupId, locale }: { groupId: string; locale: Locale }) {
    const labels = getMessages(locale).checkout
    const { ownerUserId, runProtected } = useParticipantSession()
    const [client] = useState(() => new QueryClient())
    const checkedDeadlines = useRef(new Set<string>())
    const readSequence = useRef(0)
    const query = useQuery<CheckoutSnapshot | null>(
        {
            queryKey: ['checkout', ownerUserId, groupId, locale],
            retry: false,
            networkMode: 'always',
            gcTime: 0,
            refetchOnWindowFocus: false,
            queryFn: async () => {
                const sequence = ++readSequence.current

                const checkSequence = () => {
                    if (sequence !== readSequence.current) {
                        throw new Error('checkout_read_superseded')
                    }
                }

                const path = `/api/participant/registration-groups/${encodeURIComponent(groupId)}`
                const responses = []

                // Общая граница сессии допускает одну защищённую операцию за раз.
                for (const url of [
                    `${path}?${new URLSearchParams({ locale })}`,
                    `${path}/payment-status`,
                ]) {
                    checkSequence()
                    responses.push(
                        await runProtected(ownerUserId, async () =>
                            fetch(url, {
                                method: 'GET',
                                credentials: 'same-origin',
                                cache: 'no-store',
                                headers: { 'X-Participant-Owner-Id': ownerUserId },
                            }),
                        ),
                    )

                    if (responses.at(-1) === null) {
                        throw new Error('checkout_read_interrupted')
                    }
                }

                const [groupResponse, statusResponse] = responses
                checkSequence()

                if (groupResponse?.status === 404 || statusResponse?.status === 404) {
                    return null
                }

                if (groupResponse?.status !== 200 || statusResponse?.status !== 200) {
                    throw new Error('checkout_read_failed')
                }

                const { group } = zMyRegistrationGroupResponse.parse(await groupResponse.json())
                const snapshot = zGroupPaymentStatusResponse.parse(await statusResponse.json())
                checkSequence()

                if (
                    group.groupId !== groupId ||
                    snapshot.groupId !== groupId ||
                    group.eventId !== snapshot.eventId
                ) {
                    throw new Error('checkout_resource_mismatch')
                }

                const participants = new Map(
                    group.seats.map((seat) => [seat.registrationId, seat.participant]),
                )
                const seats = snapshot.seats.map((seat) => {
                    const participant = participants.get(seat.registrationId)

                    if (participant === undefined) {
                        throw new Error('checkout_participant_missing')
                    }

                    return { ...seat, participant }
                })

                const payAllowed =
                    group.isGroupAuthor &&
                    group.seats.some(
                        (seat) =>
                            seat.actions.pay?.allowed &&
                            seat.actions.pay.paymentVersion === snapshot.paymentVersion,
                    )
                const awaitingReconciliation = group.seats.some(
                    (seat) =>
                        seat.actions.pay?.paymentVersion === snapshot.paymentVersion &&
                        seat.actions.pay.reason === 'awaiting_reconciliation',
                )
                return { ...snapshot, seats, payAllowed, awaitingReconciliation }
            },
        },
        client,
    )

    const snapshot = query.isSuccess && !query.isFetching ? query.data : undefined
    const payment = useCheckoutPayment(groupId, async () => {
        const result = await query.refetch()

        if (result.isError || result.isFetching || result.data === undefined) {
            throw new Error('checkout_read_failed')
        }
        return result.data
    })
    const paymentLabels = getMessages(locale).registration
    const paymentMessage = snapshot?.awaitingReconciliation
        ? labels.paymentWaiting
        : {
              idle: null,
              busy: labels.paymentLoading,
              unknown: labels.paymentUnknown,
              storage: paymentLabels.storageUnavailable,
              rejected: labels.paymentRejected,
              waiting: snapshot?.offer ? null : labels.paymentWaiting,
              unavailable: labels.paymentUnavailable,
              conflict: labels.paymentConflict,
          }[payment.state]

    const refreshDeadline = () => {
        const deadline = snapshot?.holdExpiresAt

        if (
            deadline !== null &&
            deadline !== undefined &&
            !checkedDeadlines.current.has(deadline)
        ) {
            checkedDeadlines.current.add(deadline)
            void query.refetch()
        }
    }

    return (
        <div className="grid min-w-0 gap-4" aria-busy={query.isFetching}>
            {query.isFetching ? <p role="status">{labels.loading}</p> : null}
            {query.isError ? <p role="alert">{labels.failed}</p> : null}
            {snapshot === null ? <p role="status">{labels.unavailable}</p> : null}
            {snapshot ? (
                <Checkout
                    key={snapshot.holdExpiresAt ?? 'free'}
                    snapshot={snapshot}
                    locale={locale}
                    paymentBlocked={
                        payment.operation !== null ||
                        payment.state === 'busy' ||
                        payment.state === 'conflict'
                    }
                    onDeadline={refreshDeadline}
                    onPay={() => {
                        void payment.pay()
                    }}
                />
            ) : null}
            {paymentMessage !== null ? <p role="status">{paymentMessage}</p> : null}
            {payment.operation !== null && payment.state === 'unknown' ? (
                <Button
                    type="button"
                    className="w-fit"
                    disabled={query.isFetching || snapshot === undefined}
                    onClick={() => {
                        void payment.pay()
                    }}
                >
                    {labels.recoverPayment}
                </Button>
            ) : null}
            {payment.state === 'storage' ? (
                <Button
                    type="button"
                    className="w-fit"
                    disabled={query.isFetching || snapshot === undefined}
                    onClick={() => {
                        void payment.pay(true)
                    }}
                >
                    {paymentLabels.continueWithoutRecovery}
                </Button>
            ) : null}
            <Button
                type="button"
                variant="outline"
                disabled={query.isFetching || payment.state === 'busy'}
                onClick={() => {
                    void query.refetch()
                }}
            >
                {labels.retry}
            </Button>
        </div>
    )
}

'use client'

import type { Locale } from '#/i18n/messages'
import type { CheckoutSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'

import { zGroupPaymentStatusResponse, zMyRegistrationGroupResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { QueryClient, useQuery } from '@tanstack/react-query'
import { useEffect, useEffectEvent, useRef, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { Checkout } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'
import { isCheckoutCancelled } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout-payment'
import { useCheckoutPayment } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/use-checkout-payment'

function useCheckoutReturn(refresh: () => void, blocked: boolean) {
    const refreshOnReturn = useEffectEvent(() => {
        if (!blocked) {
            refresh()
        }
    })

    useEffect(() => {
        const show = (event: PageTransitionEvent) => {
            if (event.persisted) {
                refreshOnReturn()
            }
        }

        const focus = () => refreshOnReturn()

        const visibility = () => {
            if (document.visibilityState === 'visible') {
                refreshOnReturn()
            }
        }

        globalThis.addEventListener('pageshow', show)
        globalThis.addEventListener('focus', focus)
        document.addEventListener('visibilitychange', visibility)

        return () => {
            globalThis.removeEventListener('pageshow', show)
            globalThis.removeEventListener('focus', focus)
            document.removeEventListener('visibilitychange', visibility)
        }
    }, [])
}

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
                        (payment.status === 'succeeded' ||
                            payment.signedSuccessReceivedAt !== null)) ||
                    group.seats.some(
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
        const result = await query.refetch({ cancelRefetch: false })

        if (result.isError || result.isFetching || result.data === undefined) {
            throw new Error('checkout_read_failed')
        }
        return result.data
    })
    useCheckoutReturn(() => {
        void query.refetch({ cancelRefetch: false })
    }, payment.state === 'busy')

    const refreshDeadline = () => {
        const deadline = snapshot?.holdExpiresAt

        if (
            deadline !== null &&
            deadline !== undefined &&
            !checkedDeadlines.current.has(deadline)
        ) {
            checkedDeadlines.current.add(deadline)
            void query.refetch({ cancelRefetch: false })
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
            <CheckoutPaymentFeedback locale={locale} payment={payment} snapshot={snapshot} />
            <Button
                type="button"
                variant="outline"
                disabled={query.isFetching || payment.state === 'busy'}
                onClick={() => {
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {labels.retry}
            </Button>
        </div>
    )
}

function CheckoutPaymentFeedback({
    locale,
    payment,
    snapshot,
}: {
    locale: Locale
    payment: ReturnType<typeof useCheckoutPayment>
    snapshot: CheckoutSnapshot | null | undefined
}) {
    const labels = getMessages(locale).checkout
    const paymentLabels = getMessages(locale).registration

    if (snapshot != null && isCheckoutCancelled(snapshot)) {
        return null
    }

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
    const recoveryVisible =
        snapshot != null && payment.operation !== null && payment.state === 'unknown'
    const memoryVisible = snapshot != null && payment.state === 'storage'

    return (
        <>
            {paymentMessage !== null ? <p role="status">{paymentMessage}</p> : null}
            {recoveryVisible ? (
                <Button
                    type="button"
                    className="w-fit"
                    onClick={() => {
                        void payment.pay()
                    }}
                >
                    {labels.recoverPayment}
                </Button>
            ) : null}
            {memoryVisible ? (
                <Button
                    type="button"
                    className="w-fit"
                    onClick={() => {
                        void payment.pay(true)
                    }}
                >
                    {paymentLabels.continueWithoutRecovery}
                </Button>
            ) : null}
        </>
    )
}

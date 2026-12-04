'use client'

import type { Locale } from '#/i18n/messages'
import type { CheckoutSnapshot } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'

import { Button } from '@repo/core/button'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { ArrowLeft } from 'lucide-react'
import Link from 'next/link'
import { useEffect, useEffectEvent, useRef } from 'react'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { readCheckout } from '#/modules/registration/read-checkout'
import { Checkout } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'
import { isCheckoutCancelled } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-payment'
import { useCheckoutPayment } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/use-checkout-payment'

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

        globalThis.addEventListener('pageshow', show)
        return () => globalThis.removeEventListener('pageshow', show)
    }, [])
}

interface CheckoutReaderProps {
    groupId: string
    locale: Locale
}

export function CheckoutReader({ groupId, locale }: CheckoutReaderProps) {
    const { ownerUserId } = useParticipantSession()

    return (
        <CheckoutReading
            key={`${ownerUserId}:${groupId}:${locale}`}
            groupId={groupId}
            locale={locale}
        />
    )
}

function CheckoutReading({ groupId, locale }: CheckoutReaderProps) {
    const labels = getMessages(locale).checkout
    const session = useParticipantSession()
    const { ownerUserId } = session
    const checkedDeadlines = useRef(new Set<string>())
    const client = useQueryClient()
    const options = {
        queryKey: participantKeys.checkout(ownerUserId, locale, groupId),
        retry: false,
        networkMode: 'always' as const,
        gcTime: 0,
        staleTime: 0,
        queryFn: async () => readCheckout(session, { groupId, locale }),
    }

    const payment = useCheckoutPayment(groupId, async () => client.query(options))
    const query = useQuery({
        ...options,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        refetchOnWindowFocus: payment.state !== 'busy',
    })
    const snapshot = query.data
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
            <header className="grid gap-6">
                {query.data && (
                    <Link className={`
                        inline-flex w-fit items-center gap-2 text-sm font-bold text-muted-foreground
                        hover:text-foreground
                    `} href={localizedPath(`/events/${encodeURIComponent(query.data.eventId)}`, locale)}>
                        <ArrowLeft aria-hidden="true" size={18} />
                        {getMessages(locale).registration.backToEvent}
                    </Link>
                )}
                <h1 className="font-display text-3xl">{labels.title}</h1>
                <p className="max-w-xl text-muted-foreground">{labels.intro}</p>
            </header>
            {query.isFetching && snapshot === undefined ? (
                <p role="status">{labels.loading}</p>
            ) : null}
            {query.isError ? <p role="alert">{labels.failed}</p> : null}
            {snapshot === null ? <p role="status">{labels.unavailable}</p> : null}
            {snapshot ? (
                <Checkout
                    key={snapshot.holdExpiresAt ?? 'free'}
                    snapshot={snapshot}
                    locale={locale}
                    refreshing={query.isFetching || query.isError}
                    paying={payment.state === 'busy'}
                    paymentBlocked={payment.operation !== null || payment.state === 'conflict'}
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

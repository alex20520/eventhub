'use client'

import type { MyRegistrationGroupResponse, MyRegistrationResponse } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Spinner } from '@repo/core/spinner'
import { useQuery } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { CabinetRateLimitError, readCabinetDetail } from '#/modules/cabinet/read-cabinet-detail'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { CabinetGroup } from '@/[locale]/(private)/cabinet/_components/cabinet-group'
import { CabinetPlace } from '@/[locale]/(private)/cabinet/_components/cabinet-place'
import { CabinetPlaceHeader } from '@/[locale]/(private)/cabinet/_components/cabinet-place-record'
import { useCabinetActionBoundary } from '@/[locale]/(private)/cabinet/_components/use-cabinet-action-boundary'

type DetailData = MyRegistrationGroupResponse | MyRegistrationResponse

interface DetailProps {
    kind: 'event' | 'group' | 'place'
    locale: Locale
    paymentReturn?: boolean
    resourceId: string
}

export function CabinetDetailReader(props: DetailProps) {
    const session = useParticipantSession()

    return (
        <CabinetDetailReading
            key={`${session.ownerUserId}:${props.locale}:${props.kind}:${props.resourceId}`}
            {...props}
        />
    )
}

function useDetailQuery({ kind, locale, paymentReturn, resourceId }: DetailProps) {
    const session = useParticipantSession()
    const { ownerUserId } = session
    const deadline = useRef<number | null>(null)
    const query = useQuery<DetailData | null>({
        queryKey: participantKeys.detail(ownerUserId, kind, locale, resourceId),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        refetchOnReconnect: false,
        refetchOnWindowFocus: ({ state }) => {
            if (
                state.error instanceof CabinetRateLimitError &&
                (state.error.retryAt ?? 0) > Date.now()
            ) {
                return false
            }

            deadline.current = null
            return kind !== 'place' || state.data != null
        },
        queryFn: async ({ signal }) =>
            readCabinetDetail(session, { kind, locale, resourceId, signal }),
    })
    const checking = isPaymentProcessing(query.data, paymentReturn)
    const pending = checking || hasPendingFinancialResult(detailSeats(query.data))
    const { fetchStatus, isError, refetch } = query
    useEffect(() => {
        if (!pending || isError) {
            deadline.current = null
            return
        }

        deadline.current ??= Date.now() + 60_000

        if (fetchStatus !== 'idle' || Date.now() >= deadline.current) {
            return
        }

        const timer = setTimeout(() => {
            if (
                document.visibilityState === 'visible' &&
                deadline.current !== null &&
                Date.now() < deadline.current
            ) {
                void refetch({ cancelRefetch: false })
            }
        }, 3000)
        return () => clearTimeout(timer)
    }, [pending, fetchStatus, isError, query.dataUpdatedAt, refetch])

    return { query, checking, unresolved: pending }
}

function useRetryDeadline(retryAt: number | null) {
    const [elapsedDeadline, setElapsedDeadline] = useState<number | null>(null)
    const blocked = retryAt !== null && elapsedDeadline !== retryAt
    useEffect(() => {
        if (retryAt === null) {
            return
        }

        let timer: ReturnType<typeof setTimeout>

        function wake() {
            const remaining = retryAt! - Date.now()

            if (remaining > 0) {
                timer = setTimeout(wake, Math.min(remaining, 2_147_483_647))
            } else {
                setElapsedDeadline(retryAt)
            }
        }

        wake()
        return () => clearTimeout(timer)
    }, [retryAt])

    return blocked
}

function CabinetDetailReading({ kind, locale, paymentReturn, resourceId }: DetailProps) {
    const labels = getMessages(locale).cabinet
    const { checking, query, unresolved } = useDetailQuery({
        kind,
        locale,
        paymentReturn,
        resourceId,
    })
    const { data } = query
    const detailLabels = data != null && 'registration' in data ? labels.place : labels.groupDetails
    const seats = detailSeats(data)

    const retryAt = query.error instanceof CabinetRateLimitError ? query.error.retryAt : null
    const blocked = useRetryDeadline(retryAt)

    function refreshDetail() {
        if (!blocked) {
            void query.refetch({ cancelRefetch: false })
        }
    }

    const [acceptedSnapshot, setAcceptedSnapshot] = useState<number | null>(null)

    function refreshAfterCancellation() {
        setAcceptedSnapshot(query.dataUpdatedAt)
        void query.refetch()
    }

    useCabinetActionBoundary(seats, refreshDetail)
    const hasData = data != null
    const failed = query.isError || query.data === undefined
    const readErrorLabel = hasData ? labels.refreshFailed : labels.failed
    const announcement =
        query.dataUpdatedAt > 0 && !query.isError && !query.isFetching ? detailLabels.updated : ''

    const allCancelled = seats.length > 0 && seats.every((seat) => seat.status === 'cancelled')
    const refreshButton = (!allCancelled || unresolved || failed) && (
        <Button
            type="button"
            variant="outline"
            className="justify-self-start"
            disabled={blocked}
            loading={query.isFetching}
            focusableWhenDisabled
            onClick={refreshDetail}
        >
            {query.isFetching ? detailLabels.refreshing : detailLabels.refresh}
        </Button>
    )

    const paymentText = getMessages(locale).paymentResult
    const paymentNotice = checking && (
        <div role="status" className="flex items-center gap-3">
            <Spinner className="size-6 rounded-full bg-warning-soft text-warning" />
            <strong className="text-sm">{paymentText.waitingConfirmation}</strong>
        </div>
    )

    return (
        <div className="grid gap-6" aria-busy={query.isFetching}>
            {kind !== 'group' && !hasData ? <CabinetPlaceHeader locale={locale} /> : null}
            {failed && (
                <p role="alert">
                    {acceptedSnapshot === query.dataUpdatedAt && (
                        <>{labels.cancellationResult.accepted} </>
                    )}
                    {query.error instanceof CabinetRateLimitError
                        ? labels.readRateLimited
                        : readErrorLabel}
                    {blocked &&
                        ` ${labels.cancellationResult.retryAfter} ${new Date(
                            retryAt!,
                        ).toLocaleString(locale)}`}
                </p>
            )}
            {unresolved && <p>{labels.pendingFinancialRefresh}</p>}
            {query.data === null ? <p role="status">{labels.unavailable}</p> : null}
            <CabinetDetailContent
                paymentNotice={paymentNotice}
                data={data}
                locale={locale}
                refreshButton={refreshButton}
                onAccepted={refreshAfterCancellation}
            />
            <p role="status" className="sr-only">
                {announcement}
            </p>
            {(!hasData || (data != null && 'registration' in data)) && refreshButton}
        </div>
    )
}

function CabinetDetailContent({
    data,
    locale,
    onAccepted,
    paymentNotice,
    refreshButton,
}: {
    data: DetailData | null | undefined
    locale: Locale
    paymentNotice: ReactNode
    refreshButton: ReactNode
    onAccepted: () => void
}) {
    if (data == null) {
        return null
    }

    return 'registration' in data ? (
        <CabinetPlace
            paymentNotice={paymentNotice}
            item={data.registration}
            locale={locale}
            onAccepted={onAccepted}
        />
    ) : (
        <CabinetGroup
            paymentNotice={paymentNotice}
            group={data.group}
            locale={locale}
            refreshButton={refreshButton}
            onAccepted={onAccepted}
        />
    )
}

function isDetailAuthor(data: DetailData | null | undefined) {
    if (data == null) {
        return false
    }

    return 'group' in data ? data.group.isGroupAuthor : data.registration.isGroupAuthor
}

function isPaymentProcessing(data: DetailData | null | undefined, paymentReturn?: boolean) {
    const seats = detailSeats(data)
    const payments = seats.flatMap((seat) => seat.payment ?? [])

    if (paymentReturn && isDetailAuthor(data) && payments.length === 0) {
        return seats.some((seat) => seat.status === 'pending_payment')
    }
    return payments.some(
        (payment) =>
            payment.accountedAt === null &&
            (['created', 'pending', 'succeeded', 'uncertain'].includes(payment.status) ||
                payment.signedSuccessReceivedAt !== null),
    )
}

function hasPendingFinancialResult(seats: ReturnType<typeof detailSeats>) {
    return seats.some(
        (seat) =>
            seat.refund?.some(
                (refund) => refund.status === 'reserved' || refund.status === 'uncertain',
            ) ||
            seat.financial?.status === 'refund_pending' ||
            seat.financial?.status === 'awaiting_reconciliation' ||
            seat.payment?.some(
                (payment) =>
                    payment.reviewStatus === 'open' || payment.reviewStatus === 'refund_pending',
            ) === true,
    )
}

function detailSeats(data: DetailData | null | undefined) {
    if (data === undefined || data === null) {
        return []
    }

    return 'registration' in data ? [data.registration] : data.group.seats
}

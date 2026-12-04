'use client'

import type { MyRegistrationGroupResponse, MyRegistrationResponse } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Spinner } from '@repo/core/spinner'
import { useQuery } from '@tanstack/react-query'

import { getMessages } from '#/i18n/messages'
import { readCabinetDetail } from '#/modules/cabinet/read-cabinet-detail'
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
    return useQuery<DetailData | null>({
        queryKey: participantKeys.detail(ownerUserId, kind, locale, resourceId),
        gcTime: 0,
        staleTime: 0,
        retry: false,
        refetchOnMount: (resource) => resource.state.isInvalidated,
        refetchOnReconnect: false,
        refetchOnWindowFocus: (resource) =>
            kind !== 'place' || (resource.state.data != null && resource.state.status !== 'error'),
        refetchInterval: ({ state }) => {
            const snapshot = state.data

            if (!snapshot) {
                return false
            }

            const pending =
                isPaymentProcessing(snapshot, paymentReturn) ||
                hasPendingFinancialResult(detailSeats(snapshot))
            return pending ? 3000 : false
        },
        queryFn: async ({ signal }) =>
            readCabinetDetail(session, { kind, locale, resourceId, signal }),
    })
}

function CabinetDetailReading({ kind, locale, paymentReturn, resourceId }: DetailProps) {
    const labels = getMessages(locale).cabinet
    const query = useDetailQuery({ kind, locale, paymentReturn, resourceId })
    const { data } = query
    const detailLabels = data != null && 'registration' in data ? labels.place : labels.groupDetails
    const seats = detailSeats(data)

    const checking = isPaymentProcessing(data, paymentReturn)

    function refreshDetail() {
        query.refetch().catch(() => undefined)
    }

    useCabinetActionBoundary(seats, refreshDetail)
    const hasData = data != null
    const failed = query.isError || query.data === undefined
    const announcement =
        query.dataUpdatedAt > 0 && !query.isError && !query.isFetching ? detailLabels.updated : ''

    const allCancelled = seats.length > 0 && seats.every((seat) => seat.status === 'cancelled')
    const refreshButton = !allCancelled && (
        <Button
            type="button"
            variant="outline"
            className="justify-self-start"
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
            {failed ? <p role="alert">{hasData ? labels.refreshFailed : labels.failed}</p> : null}
            {query.data === null ? <p role="status">{labels.unavailable}</p> : null}
            <CabinetDetailContent
                paymentNotice={paymentNotice}
                data={data}
                locale={locale}
                refreshButton={refreshButton}
                onAccepted={refreshDetail}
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

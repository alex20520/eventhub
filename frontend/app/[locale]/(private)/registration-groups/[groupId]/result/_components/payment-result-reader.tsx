'use client'

import type { Locale } from '#/i18n/messages'
import type { PaymentResultSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-read'

import { Button } from '@repo/core/button'
import { focusManager, useQuery } from '@tanstack/react-query'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { PaymentResult } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result'
import { readPaymentResult } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-read'

export function PaymentResultReader({ groupId, locale }: { groupId: string; locale: Locale }) {
    const { ownerUserId } = useParticipantSession()

    return (
        <PaymentResultReading
            key={`${ownerUserId}:${groupId}:${locale}`}
            groupId={groupId}
            locale={locale}
        />
    )
}

function PaymentResultReading({ groupId, locale }: { groupId: string; locale: Locale }) {
    const labels = getMessages(locale).paymentResult
    const { ownerUserId, runProtected } = useParticipantSession()
    const read = async () =>
        readPaymentResult(groupId, locale, async (url) =>
            runProtected(ownerUserId, async () =>
                fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-Participant-Owner-Id': ownerUserId },
                }),
            ),
        )
    const query = useQuery<PaymentResultSnapshot | null>({
        queryKey: ['payment-result', ownerUserId, groupId, locale],
        enabled: () => focusManager.isFocused(),
        retry: false,
        networkMode: 'always',
        gcTime: 0,
        staleTime: 0,
        refetchOnReconnect: false,
        queryFn: read,
    })

    return (
        <div className="grid min-w-0 gap-4" aria-busy={query.isFetching}>
            {query.isFetching ? <p role="status">{labels.loading}</p> : null}
            {query.isError ? <p role="alert">{labels.failed}</p> : null}
            {query.data !== undefined ? (
                query.data === null ? (
                    <p role="status">{labels.unavailable}</p>
                ) : (
                    <PaymentResult snapshot={query.data} locale={locale} />
                )
            ) : null}
            <Button
                type="button"
                variant="outline"
                disabled={query.isFetching}
                onClick={() => {
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {labels.refresh}
            </Button>
        </div>
    )
}

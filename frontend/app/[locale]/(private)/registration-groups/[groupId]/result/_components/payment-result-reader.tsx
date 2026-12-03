'use client'

import type { Locale } from '#/i18n/messages'
import type { PaymentResultSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-read'

import { Button } from '@repo/core/button'
import { focusManager, useQuery } from '@tanstack/react-query'
import { useRef } from 'react'

import { getMessages } from '#/i18n/messages'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { PaymentResult } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result'
import { isPaymentResultPending } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-polling'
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
    const cycle = useRef({ deadline: 0, revision: 0 })

    const restartCycle = () => {
        cycle.current.deadline = Date.now() + 60_000
        cycle.current.revision++
    }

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
        refetchOnWindowFocus: () => {
            restartCycle()
            return 'always'
        },
        refetchOnReconnect: false,
        refetchIntervalInBackground: false,
        refetchInterval: ({ state }) =>
            state.fetchStatus === 'idle' &&
            state.status === 'success' &&
            isPaymentResultPending(state.data ?? null) &&
            Date.now() + 3000 < cycle.current.deadline
                ? 3000
                : false,
        queryFn: async ({ client, queryKey }) => {
            if (cycle.current.deadline === 0) {
                restartCycle()
            }

            // Отложенный браузером тик может сработать уже после конца минуты.
            const previous = client.getQueryData<PaymentResultSnapshot | null>(queryKey)

            if (previous !== undefined && Date.now() >= cycle.current.deadline) {
                return previous
            }

            // При возврате во вкладку React Query присоединяется к уже начатому запросу.
            const shouldReadAgain = (revision: number) =>
                revision !== cycle.current.revision &&
                Date.now() < cycle.current.deadline &&
                focusManager.isFocused() &&
                client.getQueryCache().find({ queryKey, exact: true })?.isActive() === true

            for (;;) {
                const { revision } = cycle.current

                try {
                    const result = await read()

                    if (!shouldReadAgain(revision)) {
                        return result
                    }
                } catch (error) {
                    if (!shouldReadAgain(revision)) {
                        throw error
                    }
                }
            }
        },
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
                    restartCycle()
                    void query.refetch({ cancelRefetch: false })
                }}
            >
                {labels.refresh}
            </Button>
        </div>
    )
}

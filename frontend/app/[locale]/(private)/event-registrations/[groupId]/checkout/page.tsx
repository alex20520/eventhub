import type { Metadata } from 'next'

import { connection } from 'next/server'
import { Suspense } from 'react'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { getParticipantCabinet } from '#/server/cabinet-adapter'
import { readCheckoutSnapshot } from '#/server/checkout-snapshot'
import { CabinetSessionBoundary } from '@/[locale]/(private)/cabinet/_components/cabinet-session-boundary'
import { CheckoutReader } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-reader'

export const instant = false

export async function generateMetadata(): Promise<Metadata> {
    return {
        title: `${getMessages(await getLocale()).checkout.title} · EventHub`,
        robots: { index: false },
    }
}

export default function CheckoutPage(props: { params: Promise<{ groupId: string }> }) {
    return (
        <Suspense>
            <LocalizedCheckoutPage {...props} />
        </Suspense>
    )
}

async function LocalizedCheckoutPage({ params }: { params: Promise<{ groupId: string }> }) {
    const [locale, { groupId }] = await Promise.all([getLocale(), params])
    const labels = getMessages(locale)

    await connection()
    const initial = await readInitialCheckout(locale, groupId)

    return (
        <div className="mx-auto grid w-full max-w-[856px] min-w-0 gap-6">
            <CabinetSessionBoundary
                snapshotId={crypto.randomUUID()}
                recheckAccessOnRestore
                expectedOwnerUserId={initial?.ownerUserId}
                labels={labels.auth}
                returnPath={localizedPath(
                    `/event-registrations/${encodeURIComponent(groupId)}/checkout`,
                    locale,
                )}
            >
                <QuerySnapshot
                    queryKey={participantKeys.checkout(initial?.ownerUserId ?? '', locale, groupId)}
                    data={initial?.data}
                >
                    <CheckoutReader groupId={groupId} locale={locale} />
                </QuerySnapshot>
            </CabinetSessionBoundary>
        </div>
    )
}

async function readInitialCheckout(locale: Awaited<ReturnType<typeof getLocale>>, groupId: string) {
    try {
        const cabinet = await getParticipantCabinet()
        const result = await readCheckoutSnapshot(cabinet, locale, groupId)
        return {
            ownerUserId: cabinet.ownerUserId,
            data: result.response?.status === 404 ? null : result.data,
        }
    } catch {
        // Граница сессии проверит вход, клиент повторит недоступное первое чтение.
        return undefined
    }
}

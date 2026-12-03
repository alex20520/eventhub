import type { Metadata } from 'next'

import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { PaymentResultReader } from '@/[locale]/(private)/registration-groups/[groupId]/result/_components/payment-result-reader'

export const instant = false

export async function generateMetadata(): Promise<Metadata> {
    return {
        title: `${getMessages(await getLocale()).paymentResult.title} · EventHub`,
        robots: { index: false },
    }
}

export default function PaymentResultPage(props: { params: Promise<{ groupId: string }> }) {
    return (
        <Suspense>
            <LocalizedPaymentResultPage {...props} />
        </Suspense>
    )
}

async function LocalizedPaymentResultPage({ params }: { params: Promise<{ groupId: string }> }) {
    const [locale, { groupId }] = await Promise.all([getLocale(), params])
    const labels = getMessages(locale)

    return (
        <div className="mx-auto grid w-full max-w-3xl min-w-0 gap-6">
            <h1 className="font-display text-3xl">{labels.paymentResult.title}</h1>
            <ParticipantSessionBoundary
                labels={labels.auth}
                returnPath={localizedPath(
                    `/registration-groups/${encodeURIComponent(groupId)}/result`,
                    locale,
                )}
            >
                <PaymentResultReader groupId={groupId} locale={locale} />
            </ParticipantSessionBoundary>
        </div>
    )
}

import type { Metadata } from 'next'

import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { CheckoutReader } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout-reader'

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

    return (
        <div className="mx-auto grid w-full max-w-3xl min-w-0 gap-6">
            <h1 className="font-display text-3xl">{labels.checkout.title}</h1>
            <ParticipantSessionBoundary
                labels={labels.auth}
                returnPath={localizedPath(
                    `/registration-groups/${encodeURIComponent(groupId)}/checkout`,
                    locale,
                )}
            >
                <CheckoutReader groupId={groupId} locale={locale} />
            </ParticipantSessionBoundary>
        </div>
    )
}

import type { Metadata } from 'next'

import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { authReturnPath } from '#/modules/participant-session/auth-return'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'

export const instant = false

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale()).auth

    return {
        title: `${labels.eyebrow} · EventHub`,
        robots: { index: false },
    }
}

interface AuthPageProps {
    searchParams: Promise<Record<string, string | string[] | undefined>>
}

export default function AuthPage({ searchParams }: AuthPageProps) {
    return (
        <Suspense>
            <LocalizedAuthPage searchParams={searchParams} />
        </Suspense>
    )
}

async function LocalizedAuthPage({ searchParams }: AuthPageProps) {
    const [locale, search] = await Promise.all([getLocale(), searchParams])
    const labels = getMessages(locale).auth
    const returnPath = authReturnPath(search.returnTo, locale)

    return (
        <div className={`
            eventhub-container flex flex-1 items-start justify-center py-10
            sm:py-16
        `}>
            <ParticipantSessionBoundary
                labels={labels}
                reloadAfterVerification={/^\/(?:ru|en)\/(?:cabinet|organizer|admin)(?:[/?]|$)/.test(
                    returnPath,
                )}
                requireVerification={search.reauth === '1'}
                returnPath={returnPath}
            />
        </div>
    )
}

import type { Metadata } from 'next'

import { Card, CardContent } from '@repo/core/card'
import Link from 'next/link'
import { Suspense } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { RegistrationForm } from '@/[locale]/(public)/events/[id]/registration/_components/registration-form'

export const instant = false

export async function generateMetadata(): Promise<Metadata> {
    return {
        title: `${getMessages(await getLocale()).registration.title} · EventHub`,
        robots: { index: false },
    }
}

export default function RegistrationPage({ params }: { params: Promise<{ id: string }> }) {
    return (
        <Suspense>
            <LocalizedRegistrationPage params={params} />
        </Suspense>
    )
}

async function LocalizedRegistrationPage({ params }: { params: Promise<{ id: string }> }) {
    const [locale, { id }] = await Promise.all([getLocale(), params])
    const labels = getMessages(locale)
    const eventPath = `/events/${encodeURIComponent(id)}`

    return (
        <div className="mx-auto grid w-full max-w-3xl min-w-0 gap-6">
            <Link className="w-fit text-primary underline" href={localizedPath(eventPath, locale)}>
                {labels.registration.backToEvent}
            </Link>
            <h1 className="font-display text-3xl">{labels.registration.title}</h1>
            <Card className="min-w-0">
                <CardContent className="min-w-0">
                    <ParticipantSessionBoundary
                        labels={labels.auth}
                        returnPath={localizedPath(`${eventPath}/registration`, locale)}
                    >
                        <RegistrationForm
                            key={id}
                            eventId={id}
                            labels={labels.registration}
                            locale={locale}
                        />
                    </ParticipantSessionBoundary>
                </CardContent>
            </Card>
        </div>
    )
}

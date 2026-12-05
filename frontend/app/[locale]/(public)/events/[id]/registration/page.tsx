import type { Metadata } from 'next'

import { cn } from '@repo/core/cn'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'
import { ArrowLeft } from 'lucide-react'
import Link from 'next/link'
import { connection } from 'next/server'

import { QuerySnapshot } from '#/components/providers/query-provider/query-snapshot'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { participantKeys } from '#/modules/participant-session/query-keys'
import { SessionLoading } from '#/modules/participant-session/session-loading'
import { readInitialEventBooking } from '#/server/event-booking'
import { loadEvent } from '@/[locale]/(public)/events/[id]/event-loader'
import { RegistrationForm } from '@/[locale]/(public)/events/[id]/registration/_components/registration-form'

export const instant = false

export async function generateMetadata(): Promise<Metadata> {
    return {
        title: `${getMessages(await getLocale()).registration.title} · EventHub`,
        robots: { index: false },
    }
}

interface RegistrationPageProps {
    params: Promise<{ id: string }>
    searchParams: Promise<{ mode?: string | string[] }>
}

export default async function RegistrationPage({ params, searchParams }: RegistrationPageProps) {
    await connection()
    const [locale, { id }, search] = await Promise.all([getLocale(), params, searchParams])
    const initialMode = search.mode === 'group' ? 'group' : 'self'
    const labels = getMessages(locale)
    const eventPath = `/events/${encodeURIComponent(id)}`

    const result = await loadEvent(id, locale)
    const event = result && 'title' in result ? result : undefined
    const booking = event ? await readInitialEventBooking(event) : undefined

    const registrationHeading = (
        <>
            <Link className={cn(typographyPresetVariants({ preset: 'label' }), `
                inline-flex w-fit items-center gap-2 text-muted-foreground
                hover:text-foreground
            `)} href={localizedPath(eventPath, locale)}>
                <ArrowLeft aria-hidden="true" size={18} /> {labels.registration.backToEvent}
            </Link>
            <TypographyPreset as="h1" preset="page-title">
                {labels.registration.title}
            </TypographyPreset>
        </>
    )

    return (
        <TypographyPreset
            as="div"
            preset="body"
            className="mx-auto grid w-full max-w-[1216px] min-w-0 gap-6 wrap-anywhere"
        >
            <ParticipantSessionBoundary
                loadingFallback={
                    <>
                        <div className="hidden noscript:contents">
                            {registrationHeading}
                            <p>{labels.registration.javascriptRequired}</p>
                        </div>
                        <div className="noscript:hidden">
                            <SessionLoading label={labels.auth.checkingSession} />
                        </div>
                    </>
                }
                labels={labels.auth}
                returnPath={
                    localizedPath(`${eventPath}/registration`, locale) +
                    (initialMode === 'group' ? '?mode=group' : '')
                }
            >
                {registrationHeading}
                <QuerySnapshot
                    queryKey={participantKeys.booking(booking?.own.owner ?? null, locale, id)}
                    data={booking}
                >
                    <RegistrationForm
                        key={`${id}:${initialMode}`}
                        summary={
                            event && {
                                title: event.title,
                                startsAt: event.startsAt,
                                timezone: event.timezone,
                                city: event.city?.name,
                                amountMinor: event.amountMinor,
                                currency: event.currency,
                            }
                        }
                        eventId={id}
                        initialMode={initialMode}
                        labels={labels.registration}
                        locale={locale}
                    />
                </QuerySnapshot>
            </ParticipantSessionBoundary>
        </TypographyPreset>
    )
}

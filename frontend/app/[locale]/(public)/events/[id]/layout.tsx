import type { ReactNode } from 'react'

import { buttonVariants } from '@repo/core/button'
import { connection } from 'next/server'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { loadEvent } from '@/[locale]/(public)/events/[id]/event-loader'

export default async function EventLayout({
    children,
    params,
}: {
    children: ReactNode
    params: Promise<{ id: string }>
}) {
    await connection()
    const [{ id }, locale] = await Promise.all([params, getLocale()])
    const event = await loadEvent(id, locale)
    const canRegister =
        event !== null &&
        !('requestId' in event) &&
        !('status' in event) &&
        event.availability.canRegister

    return (
        <div className={`
            eventhub-container scroll-mt-20 pt-6 pb-16
            md:pt-8
        `} id="event-content" tabIndex={-1}>
            {canRegister ? (
                <noscript>
                    <a
                        className={buttonVariants({ size: 'lg' })}
                        href={localizedPath(
                            `/events/${encodeURIComponent(id)}/registration`,
                            locale,
                        )}
                    >
                        {getMessages(locale).booking.register}
                    </a>
                </noscript>
            ) : null}
            {children}
        </div>
    )
}

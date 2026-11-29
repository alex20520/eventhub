import type { Metadata } from 'next'
import type { ReactNode } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())

    return {
        description: labels.metadata.eventDescription,
        title: `${labels.metadata.eventTitle} · EventHub`,
    }
}

export default function EventLayout({ children }: Readonly<{ children: ReactNode }>) {
    return (
        <div className={`
            eventhub-container scroll-mt-20 pt-6 pb-16
            md:pt-8
        `} id="event-content" tabIndex={-1}>
            {children}
        </div>
    )
}

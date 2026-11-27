import type { Metadata } from 'next'
import type { ReactNode } from 'react'

import { Suspense } from 'react'

import { SiteFooter } from '#/components/eventhub/site-footer'
import { SiteHeader } from '#/components/eventhub/site-header'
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
        <Suspense>
            <LocalizedEventLayout>{children}</LocalizedEventLayout>
        </Suspense>
    )
}

async function LocalizedEventLayout({ children }: Readonly<{ children: ReactNode }>) {
    const locale = await getLocale()
    const labels = getMessages(locale)

    return (
        <div className="flex min-h-dvh w-full flex-col">
            <a className={`
                sr-only
                focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-50 focus:rounded-sm
                focus:bg-secondary focus:px-4 focus:py-2 focus:text-secondary-foreground
            `} href="#event-content">
                {labels.event.skip}
            </a>
            <SiteHeader locale={locale} />
            <main className={`
                eventhub-container flex-1 scroll-mt-20 pt-6 pb-16
                md:pt-8
            `} id="event-content" tabIndex={-1}>
                {children}
            </main>
            <SiteFooter locale={locale} />
        </div>
    )
}

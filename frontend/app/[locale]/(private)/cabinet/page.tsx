import type { Metadata } from 'next'

import { Suspense } from 'react'

import { StubPage } from '#/components/eventhub/stub-page'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())

    return {
        description: labels.metadata.cabinetDescription,
        robots: { index: false },
        title: `${labels.shell.myEvents} · EventHub`,
    }
}

export default function CabinetPage() {
    return (
        <Suspense>
            <LocalizedCabinetPage />
        </Suspense>
    )
}

async function LocalizedCabinetPage() {
    const locale = await getLocale()
    const t = getMessages(locale).shell

    return (
        <StubPage
            backHref={localizedPath('/', locale)}
            backLabel="EventHub"
            text={t.myEventsStub}
            title={t.myEvents}
        />
    )
}

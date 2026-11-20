import type { Metadata } from 'next'

import { Suspense } from 'react'

import { StubPage } from '#/components/eventhub/stub-page'
import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())

    return {
        description: labels.metadata.afficheDescription,
        robots: { index: false },
        title: `${labels.shell.affiche} · EventHub`,
    }
}

export default function AffichePage() {
    return (
        <Suspense>
            <LocalizedAffichePage />
        </Suspense>
    )
}

async function LocalizedAffichePage() {
    const locale = await getLocale()
    const t = getMessages(locale).shell

    return <StubPage backHref="/" backLabel="EventHub" text={t.afficheStub} title={t.affiche} />
}

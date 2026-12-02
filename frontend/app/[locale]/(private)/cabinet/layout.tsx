import type { Metadata } from 'next'
import type { ReactNode } from 'react'

import { getLocale } from '#/i18n/locale'
import { getMessages } from '#/i18n/messages'

export async function generateMetadata(): Promise<Metadata> {
    const labels = getMessages(await getLocale())
    return {
        description: labels.metadata.cabinetDescription,
        robots: { index: false, follow: false },
        title: `${labels.cabinet.title} · EventHub`,
    }
}

export default function CabinetLayout({ children }: { children: ReactNode }): ReactNode {
    return children
}

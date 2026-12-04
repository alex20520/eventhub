import type { ReactNode } from 'react'

import { headers } from 'next/headers'
import { Suspense } from 'react'

import EventLoading from '@/[locale]/(public)/events/[id]/_components/event-loading'

export default async function EventDetailsLayout({ children }: { children: ReactNode }) {
    // Полный документ читается без JavaScript. Заглушка нужна при клиентском переходе.
    return (await headers()).get('sec-fetch-dest') === 'empty' ? (
        <Suspense fallback={<EventLoading />}>{children}</Suspense>
    ) : (
        children
    )
}

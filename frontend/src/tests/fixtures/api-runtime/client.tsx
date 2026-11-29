'use client'

import { getEventOptions } from '@repo/api/query'
import { useQuery } from '@tanstack/react-query'

export function BrowserEvent() {
    const event = useQuery(getEventOptions({ path: { locale: 'ru', sourceId: 'browser' } }))
    return <output aria-label="Browser SDK">{event.data?.event.title ?? 'Loading'}</output>
}

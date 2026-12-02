'use client'

import { getEventOptions } from '@repo/api/query'
import { useQuery } from '@tanstack/react-query'

export function BrowserEvent() {
    const event = useQuery(getEventOptions({ path: { locale: 'ru', sourceId: 'browser' } }))
    const title = event.data && 'event' in event.data ? event.data.event.title : 'Loading'
    return <output aria-label="Browser SDK">{title}</output>
}

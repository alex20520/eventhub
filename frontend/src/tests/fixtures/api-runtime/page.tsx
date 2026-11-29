import { getEvent } from '@repo/api'
import { events } from '@repo/api/cache-tags'
import { zEventResponse } from '@repo/api/schemas'
import { connection } from 'next/server'
import { Suspense } from 'react'

import { BrowserEvent } from './client'

async function ServerEvent() {
    await connection()
    const { data, response } = await getEvent({
        headers: { cookie: 'mock-mode=true' },
        path: { locale: 'ru', sourceId: 'server' },
        throwOnError: true,
    })
    const event = zEventResponse.parse(data)
    return (
        <main>
            <h1>API runtime smoke</h1>
            <output aria-label="Server SDK">{event.event.title}</output>
            <output aria-label="Mock response">{response.headers.get('x-mock-mode')}</output>
            <output aria-label="Cache tag">
                {events.eventTag({ sourceId: event.event.sourceId })}
            </output>
            <BrowserEvent />
        </main>
    )
}

export default function ApiRuntimePage() {
    return (
        <Suspense fallback={<p>Loading API runtime</p>}>
            <ServerEvent />
        </Suspense>
    )
}

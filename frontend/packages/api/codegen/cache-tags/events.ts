import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const eventsTag = 'Events' as const

export function eventTag(params: { sourceId: string }): `Events:sourceId:${string}` {
    return `Events:sourceId:${params.sourceId}`
}

export async function revalidateEvents() {
    updateTag(eventsTag)
}

export async function revalidateEvent(params: { sourceId: string }): Promise<void> {
    updateTag(eventTag(params))
}

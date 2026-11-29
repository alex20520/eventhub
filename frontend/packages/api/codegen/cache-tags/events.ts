import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const eventsTag = 'Events' as const

export function eventTag(
    params: { locale: string } | { sourceId: string },
): `Events:locale:${string}` | `Events:sourceId:${string}` {
    if ('locale' in params) {
        return `Events:locale:${params.locale}`
    }
    return `Events:sourceId:${params.sourceId}`
}

export async function revalidateEvents() {
    updateTag(eventsTag)
}

export async function revalidateEvent(
    params: { locale: string } | { sourceId: string },
): Promise<void> {
    updateTag(eventTag(params))
}

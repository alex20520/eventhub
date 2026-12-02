import type { EventView } from '@repo/api'

export type { EventView } from '@repo/api'

export function checkEventTimezone(event: EventView) {
    Intl.DateTimeFormat('en', { timeZone: event.timezone })
    return event
}

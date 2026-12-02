import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const registrationsTag = 'Registrations' as const

export function registrationTag(
    params:
        | { eventId: string }
        | { registrationId: string }
        | { locale: string }
        | { groupId: string },
):
    | `Registrations:eventId:${string}`
    | `Registrations:registrationId:${string}`
    | `Registrations:locale:${string}`
    | `Registrations:groupId:${string}` {
    if ('eventId' in params) {
        return `Registrations:eventId:${params.eventId}`
    }
    if ('registrationId' in params) {
        return `Registrations:registrationId:${params.registrationId}`
    }
    if ('locale' in params) {
        return `Registrations:locale:${params.locale}`
    }
    return `Registrations:groupId:${params.groupId}`
}

export async function revalidateRegistrations() {
    updateTag(registrationsTag)
}

export async function revalidateRegistration(
    params:
        | { eventId: string }
        | { registrationId: string }
        | { locale: string }
        | { groupId: string },
): Promise<void> {
    updateTag(registrationTag(params))
}

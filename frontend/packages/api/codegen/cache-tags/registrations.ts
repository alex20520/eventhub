import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const registrationsTag = 'Registrations' as const

export function registrationTag(
    params: { locale: string } | { registrationId: string } | { groupId: string },
):
    | `Registrations:locale:${string}`
    | `Registrations:registrationId:${string}`
    | `Registrations:groupId:${string}` {
    if ('locale' in params) {
        return `Registrations:locale:${params.locale}`
    }
    if ('registrationId' in params) {
        return `Registrations:registrationId:${params.registrationId}`
    }
    return `Registrations:groupId:${params.groupId}`
}

export async function revalidateRegistrations() {
    updateTag(registrationsTag)
}

export async function revalidateRegistration(
    params: { locale: string } | { registrationId: string } | { groupId: string },
): Promise<void> {
    updateTag(registrationTag(params))
}

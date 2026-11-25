import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const registrationsTag = 'Registrations' as const

export async function revalidateRegistrations() {
    updateTag(registrationsTag)
}

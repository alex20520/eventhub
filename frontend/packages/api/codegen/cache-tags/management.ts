import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const managementTag = 'Management' as const

export function managementItemTag(
    params: { sourceId: string } | { registrationId: string },
): `Management:sourceId:${string}` | `Management:registrationId:${string}` {
    if ('sourceId' in params) {
        return `Management:sourceId:${params.sourceId}`
    }
    return `Management:registrationId:${params.registrationId}`
}

export async function revalidateManagement() {
    updateTag(managementTag)
}

export async function revalidateManagementItem(
    params: { sourceId: string } | { registrationId: string },
): Promise<void> {
    updateTag(managementItemTag(params))
}

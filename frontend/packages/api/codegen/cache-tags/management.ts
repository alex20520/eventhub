import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const managementTag = 'Management' as const

export function managementItemTag(params: { sourceId: string }): `Management:sourceId:${string}` {
    return `Management:sourceId:${params.sourceId}`
}

export async function revalidateManagement() {
    updateTag(managementTag)
}

export async function revalidateManagementItem(params: { sourceId: string }): Promise<void> {
    updateTag(managementItemTag(params))
}

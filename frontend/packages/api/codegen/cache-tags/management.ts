import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const managementTag = 'Management' as const

export async function revalidateManagement() {
    updateTag(managementTag)
}

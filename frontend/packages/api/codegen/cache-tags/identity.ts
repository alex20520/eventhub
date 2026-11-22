import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const identityTag = 'Identity' as const

export async function revalidateIdentity() {
    updateTag(identityTag)
}

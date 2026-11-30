import { updateTag } from 'next/cache'

// ВНИМАНИЕ: файл сгенерирован generate-cache-tags. Не редактируйте вручную.
import 'server-only'

export const paymentsTag = 'Payments' as const

export function paymentTag(params: { groupId: string }): `Payments:groupId:${string}` {
    return `Payments:groupId:${params.groupId}`
}

export async function revalidatePayments() {
    updateTag(paymentsTag)
}

export async function revalidatePayment(params: { groupId: string }): Promise<void> {
    updateTag(paymentTag(params))
}

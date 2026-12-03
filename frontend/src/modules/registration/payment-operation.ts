import { z } from 'zod'

import { paymentOperationContextKey } from '#/modules/participant-session/operation-context'

const paymentOperationSchema = z
    .object({
        version: z.literal(1),
        ownerUserId: z.uuid(),
        groupId: z.uuid(),
        paymentVersion: z.int().positive(),
        key: z.uuid(),
    })
    .strict()

export type PaymentOperation = z.infer<typeof paymentOperationSchema>

const contextSchema = z.object({
    ownerUserId: z.uuid(),
    operations: z.array(paymentOperationSchema),
})

function loadOperations(ownerUserId: string): PaymentOperation[] {
    const raw = sessionStorage.getItem(paymentOperationContextKey)

    if (raw === null) {
        return []
    }

    let data: unknown

    try {
        data = JSON.parse(raw)
    } catch {
        sessionStorage.removeItem(paymentOperationContextKey)
        return []
    }

    const context = contextSchema.safeParse(data)

    if (context.success && context.data.ownerUserId === ownerUserId) {
        return context.data.operations.filter((operation) => operation.ownerUserId === ownerUserId)
    }

    const legacy = paymentOperationSchema.safeParse(data)

    if (legacy.success && legacy.data.ownerUserId === ownerUserId) {
        return [legacy.data]
    }

    sessionStorage.removeItem(paymentOperationContextKey)
    return []
}

export function readPaymentOperation(
    ownerUserId: string,
    groupId: string,
): PaymentOperation | null {
    try {
        return (
            loadOperations(ownerUserId).find((operation) => operation.groupId === groupId) ?? null
        )
    } catch {
        return null
    }
}

export function savePaymentOperation(operation: PaymentOperation): boolean {
    try {
        const { groupId, ownerUserId } = operation
        const operations = loadOperations(ownerUserId).filter((entry) => entry.groupId !== groupId)
        operations.push(operation)
        sessionStorage.setItem(
            paymentOperationContextKey,
            JSON.stringify({ ownerUserId, operations }),
        )
        return true
    } catch {
        return false
    }
}

export function clearPaymentOperation(ownerUserId: string, groupId: string) {
    try {
        const operations = loadOperations(ownerUserId).filter((entry) => entry.groupId !== groupId)

        if (operations.length === 0) {
            sessionStorage.removeItem(paymentOperationContextKey)
        } else {
            sessionStorage.setItem(
                paymentOperationContextKey,
                JSON.stringify({ ownerUserId, operations }),
            )
        }
    } catch {
        // Хранилище вкладки может быть недоступно.
    }
}

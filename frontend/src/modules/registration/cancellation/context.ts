import { z } from 'zod'

import { cancellationOperationContextKey } from '#/modules/participant-session/operation-context'

const pendingCancellation = z.strictObject({
    registrationId: z.uuid(),
    key: z.uuid(),
    pending: z.literal(true),
    retryAt: z.number().int().nonnegative().max(Number.MAX_SAFE_INTEGER).nullable(),
})
const contextSchema = z.strictObject({
    ownerUserId: z.uuid(),
    cancellations: z.array(pendingCancellation),
})

export type PendingCancellation = z.infer<typeof pendingCancellation>

type Context = z.infer<typeof contextSchema>

export type CancellationStorage = Pick<Storage, 'getItem' | 'removeItem' | 'setItem'>

export function cancellationContext(storage: () => CancellationStorage, ownerUserId: string) {
    function read(): Context {
        const saved = storage().getItem(cancellationOperationContextKey)
        let value: unknown = null

        try {
            value = saved === null ? null : JSON.parse(saved)
        } catch {
            // Повреждённая запись не должна запрещать новую операцию после свежего preview.
        }

        const parsed = contextSchema.safeParse(value)

        if (parsed?.success && parsed.data.ownerUserId === ownerUserId) {
            return parsed.data
        }

        if (saved !== null) {
            storage().removeItem(cancellationOperationContextKey)
        }
        return { ownerUserId, cancellations: [] }
    }

    return {
        load(registrationId: string) {
            let operation: PendingCancellation | undefined

            try {
                const context = read()
                operation = context.cancellations.find(
                    (item) => item.registrationId === registrationId,
                )
                const probeKey = `${cancellationOperationContextKey}:probe`
                storage().setItem(probeKey, '1')
                storage().removeItem(probeKey)
                return {
                    available: true,
                    operation,
                }
            } catch {
                return { available: false, operation }
            }
        },
        save(operation: PendingCancellation) {
            try {
                const context = read()
                context.cancellations = context.cancellations.filter(
                    (item) => item.registrationId !== operation.registrationId,
                )
                context.cancellations.push(operation)
                storage().setItem(cancellationOperationContextKey, JSON.stringify(context))
                return true
            } catch {
                return false
            }
        },
        remove(operation: PendingCancellation) {
            try {
                const context = read()
                context.cancellations = context.cancellations.filter(
                    (item) =>
                        item.registrationId !== operation.registrationId ||
                        item.key !== operation.key,
                )

                if (context.cancellations.length === 0) {
                    storage().removeItem(cancellationOperationContextKey)
                } else {
                    storage().setItem(cancellationOperationContextKey, JSON.stringify(context))
                }
                return true
            } catch {
                return false
            }
        },
    }
}

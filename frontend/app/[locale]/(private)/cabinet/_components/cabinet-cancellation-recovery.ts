import type { CancelRegistrationResponse, MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { ParticipantSessionAccess } from '#/modules/participant-session/session-context'
import type {
    CancellationStorage,
    PendingCancellation,
} from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-context'

import { zCancelRegistrationResponse, zErrorResponse } from '@repo/api/schemas'

import { readCancellationRecovery } from '#/modules/cabinet/read-cancellation-recovery'
import { newIdempotencyKey } from '#/modules/registration/idempotency-key'
import { cancellationContext } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-context'
import { cancelRegistrationAction } from '@/[locale]/(private)/cabinet/event-registrations/[groupId]/actions'

type CancellationState =
    | { code: string; reason?: string; requestId?: string; status: 'rejected' }
    | { result: CancelRegistrationResponse; status: 'accepted' }
    | { status: 'idle' | 'limited' | 'submitting' | 'unknown' }

interface Snapshot {
    busy: boolean
    details: MyRegistrationItem | null
    recoveryReadRequired: boolean
    refreshStatus: 'done' | 'failed' | 'idle' | 'pending'
    retryAt: number | null
    state: CancellationState
    storageAvailable: boolean
    waiting: boolean
}

const safeError = zErrorResponse.shape.error
    .pick({ code: true, details: true, requestId: true })
    .partial({ details: true, requestId: true })

function retryDeadline(header: string | null, fallback: number | undefined, now: number) {
    const headerDeadline =
        header !== null && /^\d+$/.test(header)
            ? now + Number(header) * 1000
            : Date.parse(header ?? '')
    const deadline = Number.isSafeInteger(headerDeadline)
        ? headerDeadline
        : now + (fallback ?? 0) * 1000
    return Number.isSafeInteger(deadline) && deadline > now ? deadline : null
}

export function createCabinetCancellation({
    locale,
    newKey = newIdempotencyKey,
    now = Date.now,
    registrationId,
    session,
    storage = () => sessionStorage,
}: {
    locale: Locale
    registrationId: string
    session: ParticipantSessionAccess
    newKey?: () => string
    now?: () => number
    storage?: () => CancellationStorage
}) {
    const { ownerUserId } = session
    const context = cancellationContext(storage, ownerUserId)
    const listeners = new Set<() => void>()
    let operation: PendingCancellation | undefined
    let initialized = false
    let busy = false
    let snapshot: Snapshot = {
        busy: false,
        state: { status: 'idle' },
        details: null,
        refreshStatus: 'idle',
        storageAvailable: true,
        retryAt: null,
        waiting: false,
        recoveryReadRequired: false,
    }
    const initialSnapshot = snapshot

    function update(value: Partial<Snapshot>) {
        snapshot = { ...snapshot, ...value }

        for (const listener of listeners) {
            listener()
        }
    }

    function finish(state: CancellationState) {
        if (operation !== undefined && !context.remove(operation)) {
            update({ storageAvailable: false })
        }

        operation = undefined
        update({ state, retryAt: null, waiting: false })
    }

    function limit(header: string | null, body: unknown) {
        const error =
            body !== null && typeof body === 'object' && 'error' in body
                ? safeError.safeParse(body.error)
                : null
        const retryAt = retryDeadline(
            header,
            error?.success ? error.data.details?.retry_after : undefined,
            now(),
        )
        update({ retryAt, waiting: retryAt !== null })

        if (operation !== undefined) {
            operation = { ...operation, retryAt }

            if (!context.save(operation)) {
                update({ storageAvailable: false })
            }
        }
    }

    async function refresh() {
        if (busy || (snapshot.retryAt !== null && now() < snapshot.retryAt)) {
            return
        }

        busy = true
        update({ busy: true, refreshStatus: 'pending', waiting: false })

        try {
            const read = await readCancellationRecovery(session, registrationId, locale)

            if (read.status === 'limited') {
                limit(read.retryAfter, read.body)
                throw new Error('cabinet_cancellation_refresh_failed')
            }

            const { registration } = read

            if (operation !== undefined && registration.status === 'cancelled') {
                const result = zCancelRegistrationResponse.parse({
                    cancellation: registration.cancellation,
                    financial: registration.financial,
                    refunds: registration.refund ?? [],
                })

                if (
                    result.cancellation.registrationId !== registrationId ||
                    result.cancellation.groupId !== registration.groupId
                ) {
                    throw new Error('cabinet_cancellation_refresh_mismatch')
                }

                finish({ status: 'accepted', result })
            }

            update({ details: registration, refreshStatus: 'done', recoveryReadRequired: false })
        } catch {
            update({ refreshStatus: 'failed' })
        } finally {
            busy = false
            update({ busy: false })
        }
    }

    async function submit() {
        if (
            busy ||
            operation === undefined ||
            (snapshot.retryAt !== null && now() < snapshot.retryAt)
        ) {
            return
        }

        busy = true
        const currentOperation = operation
        update({ busy: true, state: { status: 'submitting' }, waiting: false })

        try {
            const response = await session.runAction(
                ownerUserId,
                async () =>
                    cancelRegistrationAction(
                        currentOperation.registrationId,
                        currentOperation.key,
                        ownerUserId,
                    ),
                { waitForIdle: true },
            )

            if (response?.kind === 'accepted') {
                const result = response.data

                if (result.cancellation.registrationId !== currentOperation.registrationId) {
                    throw new Error('cabinet_cancellation_response_mismatch')
                }

                finish({ status: 'accepted', result })
            } else if (response?.kind === 'limited') {
                limit(response.retryAfter, response)
                update({ state: { status: 'limited' } })
            } else if (response?.kind === 'rejected') {
                const { error } = response
                finish({
                    status: 'rejected',
                    code: error.code,
                    reason:
                        typeof error.details?.reason === 'string'
                            ? error.details.reason
                            : undefined,
                    requestId: error.requestId,
                })
            } else {
                update({ state: { status: 'unknown' } })
            }
        } catch {
            update({ state: { status: 'unknown' } })
        } finally {
            busy = false
        }

        if (snapshot.state.status !== 'limited' && snapshot.state.status !== 'accepted') {
            await refresh()
        }

        update({ busy: false })
    }

    return {
        getSnapshot: () => snapshot,
        getServerSnapshot: () => initialSnapshot,
        subscribe: (listener: () => void) => {
            listeners.add(listener)

            return () => {
                listeners.delete(listener)
            }
        },
        initialize: async () => {
            if (initialized) {
                return
            }

            initialized = true
            const loaded = context.load(registrationId)
            operation = loaded.operation
            const retryAt = operation?.retryAt ?? null
            update({
                storageAvailable: loaded.available,
                retryAt,
                waiting: retryAt !== null && now() < retryAt,
            })

            if (operation !== undefined) {
                update({ state: { status: 'unknown' }, recoveryReadRequired: true })
                await refresh()
            }
        },
        handleConfirm: async () => {
            if (!initialized || busy || snapshot.state.status !== 'idle') {
                return
            }

            operation ??= { registrationId, key: newKey(), pending: true, retryAt: null }
            const wasAvailable = snapshot.storageAvailable

            if (!context.save(operation)) {
                update({ storageAvailable: false })

                // Если storage отказал только сейчас, сначала показываем предупреждение, затем ждём нового подтверждения.
                if (wasAvailable) {
                    return
                }
            }

            await submit()
        },
        retry: async () => {
            if (
                !snapshot.recoveryReadRequired &&
                (snapshot.state.status === 'unknown' || snapshot.state.status === 'limited')
            ) {
                await submit()
            }
        },
        tick: async () => {
            const waiting = snapshot.retryAt !== null && now() < snapshot.retryAt
            update({ waiting })

            if (!waiting && snapshot.recoveryReadRequired) {
                return refresh()
            }
        },
        refresh,
    }
}

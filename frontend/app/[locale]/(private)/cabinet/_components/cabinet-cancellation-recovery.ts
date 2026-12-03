import type { CancelRegistrationResponse, MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { ParticipantSessionAccess } from '#/modules/participant-session/session-context'
import type {
    CancellationStorage,
    PendingCancellation,
} from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-context'

import {
    zCancelRegistrationResponse,
    zErrorResponse,
    zMyRegistrationResponse,
} from '@repo/api/schemas'

import { newIdempotencyKey } from '#/modules/registration/idempotency-key'
import { cancellationContext } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-context'

type CancellationState =
    | { code: string; reason?: string; requestId?: string; status: 'rejected' }
    | { result: CancelRegistrationResponse; status: 'accepted' }
    | { status: 'idle' | 'limited' | 'submitting' | 'unknown' }

interface Snapshot {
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

function retryDeadline(response: Response, fallback: number | undefined, now: number) {
    const header = response.headers.get('Retry-After')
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
    const { ownerUserId, runProtected } = session
    const context = cancellationContext(storage, ownerUserId)
    const listeners = new Set<() => void>()
    let operation: PendingCancellation | undefined
    let initialized = false
    let busy = false
    let snapshot: Snapshot = {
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

    async function limit(response: Response) {
        const body: unknown = await response.json().catch(() => null)
        const error =
            body !== null && typeof body === 'object' && 'error' in body
                ? safeError.safeParse(body.error)
                : null
        const retryAt = retryDeadline(
            response,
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
        update({ refreshStatus: 'pending', waiting: false })

        try {
            const search = new URLSearchParams({ locale })
            const response = await runProtected(ownerUserId, async () =>
                fetch(
                    `/api/participant/registrations/${encodeURIComponent(registrationId)}?${search}`,
                    {
                        method: 'GET',
                        cache: 'no-store',
                        credentials: 'same-origin',
                        headers: { 'x-participant-owner-id': ownerUserId },
                    },
                ),
            )

            if (response?.status === 429) {
                await limit(response)
            }

            if (response?.status !== 200) {
                throw new Error('cabinet_cancellation_refresh_failed')
            }

            const { registration } = zMyRegistrationResponse.parse(await response.json())

            if (registration.registrationId !== registrationId) {
                throw new Error('cabinet_cancellation_refresh_mismatch')
            }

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
        update({ state: { status: 'submitting' }, waiting: false })

        try {
            const response = await runProtected(ownerUserId, async () =>
                fetch(
                    `/api/participant/registrations/${encodeURIComponent(currentOperation.registrationId)}/cancellation`,
                    {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: {
                            'x-participant-owner-id': ownerUserId,
                            'Idempotency-Key': currentOperation.key,
                        },
                    },
                ),
            )

            if (response?.status === 200) {
                const result = zCancelRegistrationResponse.parse(await response.json())

                if (result.cancellation.registrationId !== currentOperation.registrationId) {
                    throw new Error('cabinet_cancellation_response_mismatch')
                }

                finish({ status: 'accepted', result })
            } else if (response?.status === 429) {
                await limit(response)
                update({ state: { status: 'limited' } })
            } else if (
                response &&
                response.status >= 400 &&
                response.status < 500 &&
                response.status !== 401
            ) {
                const body = (await response.json()) as { error?: unknown }
                const error = safeError.parse(body.error)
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

        if (snapshot.state.status !== 'limited') {
            await refresh()
        }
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

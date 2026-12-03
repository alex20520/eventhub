'use client'

import type { GroupPaymentResponse } from '@repo/api'

import type { PaymentOperation } from '#/modules/registration/payment-operation'
import type { CheckoutSnapshot } from '@/[locale]/(private)/registration-groups/[groupId]/checkout/_components/checkout'

import { zGroupPaymentResponse } from '@repo/api/schemas'
import { useEffect, useRef, useState } from 'react'
import { z } from 'zod'

import { useParticipantSession } from '#/modules/participant-session/session-context'
import { newIdempotencyKey } from '#/modules/registration/idempotency-key'
import {
    clearPaymentOperation,
    readPaymentOperation,
    savePaymentOperation,
} from '#/modules/registration/payment-operation'

type PaymentState =
    | 'busy'
    | 'conflict'
    | 'idle'
    | 'rejected'
    | 'storage'
    | 'unavailable'
    | 'unknown'
    | 'waiting'

const errorSchema = z.object({ error: z.object({ code: z.string() }) })
const refusalCodes = new Set([
    'registration_group_not_found',
    'invalid_payment_request',
    'payment_version_conflict',
    'payment_not_available',
    'payment_already_accounted',
])

export function canStartCheckoutPayment(snapshot: CheckoutSnapshot) {
    return (
        snapshot.payAllowed &&
        snapshot.holdExpiresAt !== null &&
        Date.parse(snapshot.holdExpiresAt) > Date.now() &&
        BigInt(snapshot.amountMinor) > 0n &&
        snapshot.seats.some((seat) => seat.effectiveStatus === 'pending_payment')
    )
}

function paymentRedirect(
    current: CheckoutSnapshot | null,
    attempt: GroupPaymentResponse,
    operation: PaymentOperation,
) {
    if (current === null) {
        return null
    }

    const { offer } = current

    if (current.holdExpiresAt === null || offer === null) {
        return null
    }

    const offered =
        attempt.status === 'pending' &&
        Date.parse(current.holdExpiresAt) > Date.now() &&
        current.paymentVersion === operation.paymentVersion &&
        attempt.paymentVersion === current.paymentVersion &&
        attempt.currentPaymentVersion === current.paymentVersion &&
        attempt.holdExpiresAt === current.holdExpiresAt &&
        offer.paymentId === attempt.paymentId &&
        offer.redirectUrl === attempt.redirectUrl

    return offered ? offer.redirectUrl : null
}

export function useCheckoutPayment(
    groupId: string,
    readCurrent: () => Promise<CheckoutSnapshot | null>,
) {
    const { ownerUserId, runProtected } = useParticipantSession()
    const [operation, setOperation] = useState(() => readPaymentOperation(ownerUserId, groupId))
    const pending = useRef(operation)
    const [state, setState] = useState<PaymentState>(operation === null ? 'idle' : 'unknown')
    const busy = useRef(false)
    const active = useRef(true)

    useEffect(() => {
        active.current = true

        return () => {
            active.current = false
        }
    }, [])

    function remember(value: PaymentOperation | null) {
        pending.current = value
        setOperation(value)

        if (value === null) {
            clearPaymentOperation(ownerUserId, groupId)
        }
    }

    async function prepare() {
        const previous = pending.current

        if (previous !== null && state !== 'storage') {
            return { operation: previous, startingDeadline: null }
        }

        const current = await readCurrent()

        if (!active.current) {
            return null
        }

        if (
            current === null ||
            !canStartCheckoutPayment(current) ||
            (previous !== null && previous.paymentVersion !== current.paymentVersion)
        ) {
            remember(null)
            setState('unavailable')
            return null
        }

        const prepared: PaymentOperation = previous ?? {
            version: 1,
            ownerUserId,
            groupId,
            paymentVersion: current.paymentVersion,
            key: newIdempotencyKey(),
        }
        remember(prepared)
        return { operation: prepared, startingDeadline: current.holdExpiresAt }
    }

    async function send(prepared: PaymentOperation, startingDeadline: string | null) {
        return runProtected(ownerUserId, async () => {
            if (!active.current) {
                return new Response(null, { status: 499 })
            }

            if (startingDeadline !== null && Date.parse(startingDeadline) <= Date.now()) {
                return Response.json({ error: { code: 'payment_not_available' } }, { status: 409 })
            }

            return fetch(
                `/api/participant/registration-groups/${encodeURIComponent(groupId)}/payments`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: {
                        'Content-Type': 'application/json',
                        'Idempotency-Key': prepared.key,
                        'X-Participant-Owner-Id': ownerUserId,
                    },
                    body: JSON.stringify({ paymentVersion: prepared.paymentVersion }),
                },
            )
        })
    }

    async function refuse(response: Response) {
        const parsed = errorSchema.safeParse(await response.json().catch(() => null))
        const code = parsed.success ? parsed.data.error.code : null

        if (code === 'idempotency_key_conflict') {
            setState('conflict')
            return
        }

        if ([404, 409, 422].includes(response.status) && code !== null && refusalCodes.has(code)) {
            remember(null)
            setState('unavailable')
            await readCurrent()
            return
        }

        setState('unknown')
    }

    async function accept(response: Response, prepared: PaymentOperation) {
        const attempt = zGroupPaymentResponse.parse(await response.json())

        if (attempt.groupId !== groupId) {
            throw new Error('payment_resource_mismatch')
        }

        // Даже успешный повтор POST описывает исходную попытку, а не актуальное предложение.
        const current = await readCurrent()

        if (!active.current) {
            return
        }

        if (attempt.status === 'created' || attempt.status === 'uncertain') {
            setState('unknown')
            return
        }

        remember(null)

        if (attempt.status === 'failed' || attempt.status === 'expired') {
            setState('rejected')
            return
        }

        setState('waiting')
        const redirect = paymentRedirect(current, attempt, prepared)

        if (redirect !== null) {
            globalThis.location.assign(redirect)
        }
    }

    async function pay(allowMemory = false) {
        if (busy.current || state === 'conflict') {
            return
        }

        busy.current = true
        setState('busy')

        try {
            const prepared = await prepare()

            if (prepared === null) {
                return
            }

            if (!savePaymentOperation(prepared.operation) && !allowMemory) {
                setState('storage')
                return
            }

            const response = await send(prepared.operation, prepared.startingDeadline)

            if (!active.current) {
                return
            }

            if (response === null) {
                setState('unknown')
                return
            }

            await ([200, 201, 202].includes(response.status)
                ? accept(response, prepared.operation)
                : refuse(response))
        } catch {
            if (active.current) {
                setState(pending.current === null ? 'unavailable' : 'unknown')
            }
        } finally {
            busy.current = false
        }
    }

    return { state, operation, pay }
}

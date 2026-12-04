'use client'

import type { GroupPaymentResponse } from '@repo/api'

import type { ParticipantActionResult } from '#/modules/participant-session/action-result'
import type { PaymentOperation } from '#/modules/registration/payment-operation'
import type { CheckoutSnapshot } from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout'

import { useQueryClient } from '@tanstack/react-query'
import { useEffect, useRef, useState } from 'react'

import { invalidateRegistrationQueries } from '#/modules/participant-session/query-keys'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { newIdempotencyKey } from '#/modules/registration/idempotency-key'
import {
    clearPaymentOperation,
    readPaymentOperation,
    savePaymentOperation,
} from '#/modules/registration/payment-operation'
import {
    canStartCheckoutPayment,
    checkoutPaymentRedirect,
} from '@/[locale]/(private)/event-registrations/[groupId]/checkout/_components/checkout-payment'
import { createPaymentAction } from '@/participant-actions'

type PaymentState =
    | 'busy'
    | 'conflict'
    | 'idle'
    | 'rejected'
    | 'storage'
    | 'unavailable'
    | 'unknown'
    | 'waiting'

const refusalCodes = new Set([
    'registration_group_not_found',
    'invalid_payment_request',
    'payment_version_conflict',
    'payment_not_available',
    'payment_already_accounted',
])

export function useCheckoutPayment(
    groupId: string,
    readCurrent: () => Promise<CheckoutSnapshot | null>,
) {
    const client = useQueryClient()
    const { ownerUserId, runAction } = useParticipantSession()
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
        return runAction<GroupPaymentResponse>(ownerUserId, async () => {
            if (!active.current) {
                throw new Error('checkout_inactive')
            }

            if (startingDeadline !== null && Date.parse(startingDeadline) <= Date.now()) {
                return {
                    kind: 'rejected',
                    status: 409,
                    error: { code: 'payment_not_available' },
                    retryAfter: null,
                }
            }
            return createPaymentAction(groupId, prepared.paymentVersion, prepared.key, ownerUserId)
        })
    }

    async function refuse(
        response: Exclude<ParticipantActionResult<GroupPaymentResponse>, { kind: 'accepted' }>,
    ) {
        const { code } = response.error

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

    async function accept(attempt: GroupPaymentResponse, prepared: PaymentOperation) {
        if (attempt.groupId !== groupId) {
            throw new Error('payment_resource_mismatch')
        }

        await invalidateRegistrationQueries(client, ownerUserId, groupId)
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
        const redirect = checkoutPaymentRedirect(current, attempt, prepared)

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

            await (response.kind === 'accepted'
                ? accept(response.data, prepared.operation)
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

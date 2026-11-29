import type { RegistrationCreateRequest, RegistrationResponse } from '@repo/api'

import { zRegistrationCreateRequest } from '@repo/api/schemas'

import { participantOperationContextKey } from '#/modules/participant-session/operation-context'

export type RegistrationOperationContext =
    | {
          body: RegistrationCreateRequest
          eventId: string
          key: string
          ownerUserId: string
          retryAfterUntil?: number
          status: 'conflict' | 'pending'
          version: 1
      }
    | {
          eventId: string
          groupId: string
          key: string
          ownerUserId: string
          status: 'accepted'
          version: 1
      }

const idempotencyKeyPattern =
    /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i

function validIdentifier(value: unknown, maximum = 200): value is string {
    if (typeof value !== 'string' || value.length === 0 || value.length > maximum) {
        return false
    }

    for (let index = 0; index < value.length; index += 1) {
        const codePoint = value.codePointAt(index) ?? 0

        if (
            codePoint < 0x20 ||
            codePoint === 0x7f ||
            String.raw`/\?#`.includes(value[index] ?? '')
        ) {
            return false
        }
    }

    return true
}

function validKey(value: unknown): value is string {
    return typeof value === 'string' && idempotencyKeyPattern.test(value)
}

function validRetryAfterUntil(value: unknown): value is number {
    return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0
}

export function parseRegistrationOperationContext(
    value: unknown,
): RegistrationOperationContext | null {
    if (typeof value !== 'object' || value === null) {
        return null
    }

    const context = value as Record<string, unknown>

    if (
        context.version !== 1 ||
        (context.status !== 'pending' &&
            context.status !== 'conflict' &&
            context.status !== 'accepted') ||
        !validIdentifier(context.ownerUserId) ||
        !validIdentifier(context.eventId, 100) ||
        !validKey(context.key)
    ) {
        return null
    }

    if (context.status === 'pending' || context.status === 'conflict') {
        const body = zRegistrationCreateRequest.safeParse(context.body)
        let retryAfterUntil: number | undefined

        if (context.retryAfterUntil !== undefined) {
            if (!validRetryAfterUntil(context.retryAfterUntil)) {
                return null
            }

            retryAfterUntil = context.retryAfterUntil
        }

        if (!body.success || body.data.eventId !== context.eventId) {
            return null
        }

        const parsed: RegistrationOperationContext = {
            version: 1,
            status: context.status,
            ownerUserId: context.ownerUserId,
            eventId: context.eventId,
            key: context.key,
            body: body.data,
        }

        if (retryAfterUntil !== undefined) {
            parsed.retryAfterUntil = retryAfterUntil
        }

        return parsed
    }

    return validIdentifier(context.groupId)
        ? {
              version: 1,
              status: 'accepted',
              ownerUserId: context.ownerUserId,
              eventId: context.eventId,
              key: context.key,
              groupId: context.groupId,
          }
        : null
}

export function saveRegistrationOperationContext(context: RegistrationOperationContext): boolean {
    try {
        sessionStorage.setItem(participantOperationContextKey, JSON.stringify(context))
        return true
    } catch {
        return false
    }
}

export function readRegistrationOperationContext(): RegistrationOperationContext | null {
    try {
        const raw = sessionStorage.getItem(participantOperationContextKey)

        if (raw === null) {
            return null
        }

        const context = parseRegistrationOperationContext(JSON.parse(raw))

        if (context === null) {
            sessionStorage.removeItem(participantOperationContextKey)
        }

        return context
    } catch {
        try {
            sessionStorage.removeItem(participantOperationContextKey)
        } catch {
            // Malformed data remains inaccessible and is ignored if storage is read-only.
        }
        return null
    }
}

export function saveAcceptedRegistrationOperation(
    ownerUserId: string,
    body: RegistrationCreateRequest,
    key: string,
    result: RegistrationResponse,
): boolean {
    const accepted: RegistrationOperationContext = {
        version: 1,
        status: 'accepted',
        ownerUserId,
        eventId: body.eventId,
        key,
        groupId: result.groupId,
    }

    if (saveRegistrationOperationContext(accepted)) {
        return true
    }

    // A failed replacement must not leave the original names and emails in
    // sessionStorage. Removal is best-effort because storage can reject both
    // writes and deletes.
    try {
        sessionStorage.removeItem(participantOperationContextKey)
    } catch {
        // The caller keeps the accepted group in memory and reports the limit.
    }

    return false
}

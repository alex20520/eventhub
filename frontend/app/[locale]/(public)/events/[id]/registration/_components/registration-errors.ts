import type { Locale, Messages } from '#/i18n/messages'

import { zRegistrationParticipantRequest } from '@repo/api/schemas'

import { normalizeRegistrationEmail } from '@/[locale]/(public)/events/[id]/registration/_components/registration-validation'

type RegistrationErrorCode =
    | 'already_registered'
    | 'capacity_conflict'
    | 'duplicate_participant'
    | 'event_not_found'
    | 'idempotency_key_conflict'
    | 'invalid_registration_request'
    | 'no_seats'
    | 'participant_owner_mismatch'
    | 'participant_owner_precondition_required'
    | 'rate_limited'
    | 'registration_closed'
    | 'registration_not_open'
    | 'representative_limit_exceeded'

interface RegistrationErrorDetails {
    available?: number
    emails?: string[]
    limit?: number
    registration_opens_at?: string
    remaining?: number
    retry_after?: number
}

export interface RegistrationErrorInterpretation {
    code: RegistrationErrorCode | null
    disposition: 'definitive' | 'rate-limited' | 'unknown'
    fieldEmailIndexes: number[]
    fieldMessage?: string
    message: string
    requestId?: string
    retryAfter?: number
}

const expectedStatus: Record<RegistrationErrorCode, number> = {
    already_registered: 409,
    capacity_conflict: 409,
    duplicate_participant: 422,
    event_not_found: 404,
    idempotency_key_conflict: 409,
    invalid_registration_request: 422,
    no_seats: 409,
    participant_owner_mismatch: 409,
    participant_owner_precondition_required: 428,
    rate_limited: 429,
    registration_closed: 409,
    registration_not_open: 409,
    representative_limit_exceeded: 409,
}

const knownCodes = new Set<RegistrationErrorCode>(
    Object.keys(expectedStatus) as RegistrationErrorCode[],
)

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null
}

function safeInteger(value: unknown, minimum: number): value is number {
    return typeof value === 'number' && Number.isSafeInteger(value) && value >= minimum
}

function readDetails(value: unknown): RegistrationErrorDetails {
    if (!isRecord(value)) {
        return {}
    }

    const details: RegistrationErrorDetails = {}

    if (safeInteger(value.available, 0)) {
        details.available = value.available
    }

    if (safeInteger(value.limit, 1)) {
        details.limit = value.limit
    }

    if (safeInteger(value.remaining, 0)) {
        details.remaining = value.remaining
    }

    if (safeInteger(value.retry_after, 1)) {
        details.retry_after = value.retry_after
    }

    if (typeof value.registration_opens_at === 'string') {
        const date = new Date(value.registration_opens_at)

        if (Number.isFinite(date.getTime())) {
            details.registration_opens_at = value.registration_opens_at
        }
    }

    const emails = Array.isArray(value.emails)
        ? value.emails.filter((email): email is string => typeof email === 'string')
        : []

    if (
        Array.isArray(value.emails) &&
        emails.length === value.emails.length &&
        emails.length <= 5 &&
        emails.every(
            (email) => zRegistrationParticipantRequest.shape.email.safeParse(email).success,
        )
    ) {
        details.emails = emails
    }

    return details
}

function readCode(value: unknown): RegistrationErrorCode | null {
    if (
        !isRecord(value) ||
        typeof value.code !== 'string' ||
        !knownCodes.has(value.code as RegistrationErrorCode)
    ) {
        return null
    }

    return value.code as RegistrationErrorCode
}

function findEmailIndexes(
    emails: readonly string[] | undefined,
    participants: readonly { email: string }[],
) {
    if (emails === undefined) {
        return []
    }

    const normalizedEmails = new Set(emails.map((email) => normalizeRegistrationEmail(email)))
    const indexes: number[] = []

    for (const [index, participant] of participants.entries()) {
        if (normalizedEmails.has(normalizeRegistrationEmail(participant.email))) {
            indexes.push(index)
        }
    }

    return indexes
}

function replace(template: string, values: Record<string, number | string>) {
    let message = template

    for (const [key, value] of Object.entries(values)) {
        message = message.replace(`{${key}}`, String(value))
    }

    return message
}

const requestIdPattern = /^EH-REQ-[a-f0-9]{24}$/

function readRequestId(value: unknown) {
    return typeof value === 'string' && requestIdPattern.test(value) ? value : undefined
}

function openingTime(value: string, locale: Locale) {
    const date = new Date(value)
    const offset = /(Z|[+-]\d{2}:?\d{2})$/i.exec(value)?.[1] ?? 'Z'
    const offsetMinutes =
        offset.toUpperCase() === 'Z'
            ? 0
            : (offset.startsWith('-') ? -1 : 1) *
              (Number(offset.slice(1, 3)) * 60 + Number(offset.slice(-2)))
    const shifted = new Date(date.getTime() + offsetMinutes * 60_000)
    const formatted = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'UTC',
    }).format(shifted)

    return `${formatted} (UTC${offset.toUpperCase() === 'Z' ? '' : offset})`
}

function unknown(
    labels: Messages['registration'],
    requestId?: string,
): RegistrationErrorInterpretation {
    return {
        code: null,
        disposition: 'unknown',
        fieldEmailIndexes: [],
        message: labels.submissionUnavailable,
        requestId,
    }
}

function retryAfterFromResponse(header: string | null, details: RegistrationErrorDetails) {
    if (header !== null && /^\d+$/.test(header)) {
        const value = Number(header)

        if (Number.isSafeInteger(value) && value >= 1) {
            return value
        }
    }

    return details.retry_after
}

export async function interpretRegistrationError(
    response: Response,
    labels: Messages['registration'],
    participants: readonly { email: string }[],
    locale: Locale = 'en',
): Promise<RegistrationErrorInterpretation> {
    let payload: unknown

    try {
        payload = await response.json()
    } catch {
        return unknown(labels)
    }

    return interpretRegistrationFailure(
        response.status,
        payload,
        response.headers.get('Retry-After'),
        labels,
        participants,
        locale,
    )
}

export function interpretRegistrationFailure(
    status: number,
    payload: unknown,
    retryAfterHeader: string | null,
    labels: Messages['registration'],
    participants: readonly { email: string }[],
    locale: Locale,
): RegistrationErrorInterpretation {
    if (!isRecord(payload) || !isRecord(payload.error)) {
        return unknown(labels)
    }

    const code = readCode(payload.error)
    const requestId = readRequestId(payload.error.requestId)

    if (code === null || expectedStatus[code] !== status) {
        return unknown(labels, requestId)
    }

    const details = readDetails(payload.error.details)

    switch (code) {
        case 'invalid_registration_request': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: labels.invalidRequest,
                requestId,
            }
        }
        case 'duplicate_participant': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: findEmailIndexes(details.emails, participants),
                fieldMessage: labels.emailDuplicate,
                message: labels.duplicateParticipant,
                requestId,
            }
        }
        case 'already_registered': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: findEmailIndexes(details.emails, participants),
                fieldMessage: labels.alreadyRegisteredField,
                message: labels.alreadyRegistered,
                requestId,
            }
        }
        case 'no_seats': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message:
                    details.available === undefined
                        ? labels.noSeatsGeneric
                        : replace(labels.noSeats, { available: details.available }),
                requestId,
            }
        }
        case 'representative_limit_exceeded': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message:
                    details.limit === undefined || details.remaining === undefined
                        ? labels.representativeLimitGeneric
                        : replace(labels.representativeLimit, {
                              limit: details.limit,
                              remaining: details.remaining,
                          }),
                requestId,
            }
        }
        case 'registration_not_open': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message:
                    details.registration_opens_at === undefined
                        ? labels.registrationNotOpenGeneric
                        : replace(labels.registrationNotOpen, {
                              time: openingTime(details.registration_opens_at, locale),
                          }),
                requestId,
            }
        }
        case 'registration_closed': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: labels.registrationClosed,
                requestId,
            }
        }
        case 'capacity_conflict': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: labels.capacityConflict,
                requestId,
            }
        }
        case 'event_not_found': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: labels.eventNotFound,
                requestId,
            }
        }
        case 'rate_limited': {
            const retryAfter = retryAfterFromResponse(retryAfterHeader, details)
            return {
                code,
                disposition: 'rate-limited',
                fieldEmailIndexes: [],
                message: labels.rateLimited,
                requestId,
                retryAfter,
            }
        }
        case 'idempotency_key_conflict': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: labels.idempotencyConflict,
                requestId,
            }
        }
        case 'participant_owner_mismatch':
        case 'participant_owner_precondition_required': {
            return {
                code,
                disposition: 'definitive',
                fieldEmailIndexes: [],
                message: labels.ownerChanged,
                requestId,
            }
        }
    }
}

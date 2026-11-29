import type { Messages } from '#/i18n/messages'

import { zRegistrationCreateRequest, zRegistrationParticipantRequest } from '@repo/api/schemas'
import { z } from 'zod'

type ValidationLabels = Pick<
    Messages['registration'],
    'emailDuplicate' | 'emailInvalid' | 'emailRequired' | 'nameInvalid' | 'nameRequired'
>

function localizedNameSchema(labels: ValidationLabels) {
    return z.string({ error: labels.nameInvalid }).superRefine((value, context) => {
        if (value.trim().length === 0) {
            context.addIssue({ code: 'custom', message: labels.nameRequired })
        } else if (!zRegistrationParticipantRequest.shape.name.safeParse(value).success) {
            context.addIssue({ code: 'custom', message: labels.nameInvalid })
        }
    })
}

function localizedEmailSchema(labels: ValidationLabels) {
    return z.string({ error: labels.emailInvalid }).superRefine((value, context) => {
        if (value.trim().length === 0) {
            context.addIssue({ code: 'custom', message: labels.emailRequired })
        } else if (!zRegistrationParticipantRequest.shape.email.safeParse(value).success) {
            context.addIssue({ code: 'custom', message: labels.emailInvalid })
        }
    })
}

export function createRegistrationFormSchema(labels: ValidationLabels) {
    const participantSchema = z.strictObject({
        name: localizedNameSchema(labels),
        email: localizedEmailSchema(labels),
    })

    return z
        .strictObject({
            eventId: zRegistrationCreateRequest.shape.eventId,
            participants: z.array(participantSchema).min(1).max(5),
        })
        .superRefine((value, context) => {
            for (const indexes of findDuplicateParticipantIndexes(value.participants)) {
                for (const index of indexes) {
                    context.addIssue({
                        code: 'custom',
                        message: labels.emailDuplicate,
                        path: ['participants', index, 'email'],
                    })
                }
            }
        })
}

function isBackendTrimCharacter(character: string | undefined): boolean {
    return (
        character === ' ' ||
        character === '\t' ||
        character === '\n' ||
        character === '\r' ||
        character === '\0' ||
        character === '\v'
    )
}

/**
 * Keep this in lockstep with backend EmailAddress::normalize: PHP trim()'s default character list
 * and ASCII-only strtolower().
 */
export function normalizeRegistrationEmail(value: string): string {
    let start = 0
    let end = value.length

    while (start < end && isBackendTrimCharacter(value[start])) {
        start += 1
    }

    while (end > start && isBackendTrimCharacter(value[end - 1])) {
        end -= 1
    }

    let normalized = ''

    for (const character of value.slice(start, end)) {
        const code = character.codePointAt(0)!
        normalized += code >= 65 && code <= 90 ? String.fromCodePoint(code + 32) : character
    }

    return normalized
}

export function findDuplicateParticipantIndexes(
    participants: readonly { email: unknown }[],
): number[][] {
    const indexesByEmail = new Map<string, number[]>()

    for (const [index, { email }] of participants.entries()) {
        if (
            typeof email !== 'string' ||
            !zRegistrationParticipantRequest.shape.email.safeParse(email).success
        ) {
            continue
        }

        const normalizedEmail = normalizeRegistrationEmail(email)
        const indexes = indexesByEmail.get(normalizedEmail)

        if (indexes) {
            indexes.push(index)
        } else {
            indexesByEmail.set(normalizedEmail, [index])
        }
    }

    return [...indexesByEmail.values()].filter((indexes) => indexes.length > 1)
}

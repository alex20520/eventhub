import type { Messages } from '#/i18n/messages'

import { zCreateSessionBody, zRequestEmailCodeBody } from '@repo/api/schemas'
import { z } from 'zod'

// The API contract is the single source of truth for field shape rules.
// Local validation only layers the required/format message distinction on top
// of it, without reimplementing the email or code format as a local regex.
const emailShape = zRequestEmailCodeBody.shape.email
const codeShape = zCreateSessionBody.shape.code

export function createEmailSchema(labels: Messages['auth']) {
    return z.object({
        email: z.string().superRefine((value, ctx) => {
            if (value.trim() === '') {
                ctx.addIssue({
                    code: 'custom',
                    message: labels.emailRequired,
                })
                return
            }

            if (!emailShape.safeParse(value).success) {
                ctx.addIssue({
                    code: 'custom',
                    message: labels.emailInvalid,
                })
            }
        }),
    })
}

export function createCodeSchema(labels: Messages['auth']) {
    return z.object({
        code: z.string().superRefine((value, ctx) => {
            if (value === '') {
                ctx.addIssue({
                    code: 'custom',
                    message: labels.codeRequired,
                })
                return
            }

            if (!codeShape.safeParse(value).success) {
                ctx.addIssue({
                    code: 'custom',
                    message: labels.codeInvalid,
                })
            }
        }),
    })
}

export type EmailValues = z.infer<ReturnType<typeof createEmailSchema>>
export type CodeValues = z.infer<ReturnType<typeof createCodeSchema>>

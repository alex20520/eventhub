'use client'

import type { Messages } from '#/i18n/messages'
import type { EmailValues } from '#/modules/participant-session/auth/auth-validation'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button } from '@repo/core/button'
import { Field, FieldError, FieldLabel } from '@repo/core/field'
import { Input } from '@repo/core/input'
import { TypographyPreset } from '@repo/core/typography'
import { useEffect, useId, useRef, useState } from 'react'
import { useForm } from 'react-hook-form'

import { requestParticipantEmailCode } from '#/modules/participant-session/auth/auth-email-code'
import { createEmailSchema } from '#/modules/participant-session/auth/auth-validation'

export interface AuthCodeStep {
    accepted: boolean
    email: string
}

type RequestError =
    | { email: string; kind: 'network' }
    | { kind: 'forbidden' }
    | { kind: 'rate'; retryAfter: string | null }

export function AuthEmail({
    focusEmail = false,
    initialEmail = '',
    labels,
    onContinue,
}: {
    focusEmail?: boolean
    initialEmail?: string
    labels: Messages['auth']
    onContinue: (_step: AuthCodeStep) => void
}) {
    const emailRef = useRef<HTMLInputElement>(null)
    useEffect(() => {
        if (focusEmail) {
            emailRef.current?.focus()
        }
    }, [focusEmail])

    // One lock for the whole request: only its owner releases the form, so a
    // repeated submit cannot race it or replace its outcome.
    const requestPending = useRef(false)
    const [error, setError] = useState<RequestError | null>(null)

    const {
        formState: { errors, isSubmitting },
        handleSubmit,
        register,
        setError: setFieldError,
    } = useForm<EmailValues>({
        defaultValues: { email: initialEmail },
        mode: 'all',
        resolver: zodResolver(createEmailSchema(labels)),
    })

    const emailField = register('email')

    async function submitEmail(value: EmailValues): Promise<void> {
        if (requestPending.current) {
            return
        }

        requestPending.current = true
        setError(null)

        try {
            const result = await requestParticipantEmailCode(value.email)

            if (result.status === 'accepted') {
                onContinue({ email: value.email, accepted: true })
            } else if (result.status === 'forbidden') {
                setError({ kind: 'forbidden' })
            } else if (result.status === 'rate-limited') {
                setError({ kind: 'rate', retryAfter: result.retryAfter })
            } else if (result.status === 'invalid-email') {
                setFieldError('email', { type: 'server', message: labels.emailInvalid })
            } else {
                setError({ kind: 'network', email: value.email })
            }
        } finally {
            requestPending.current = false
        }
    }

    // The lock is checked before react-hook-form validation on purpose: running
    // validation for a submit that will not start a request would also run its
    // isSubmitting cycle, which unlocks the form while the request is pending.
    function submitForm(event: React.SubmitEvent<HTMLFormElement>): void {
        event.preventDefault()

        if (requestPending.current) {
            return
        }

        void handleSubmit(submitEmail)(event)
    }

    const reactId = useId().replaceAll(':', '')
    const controlId = `email-${reactId}`
    const errorId = `${controlId}-error`
    const labelId = `${controlId}-label`

    return (
        <TypographyPreset as="div" preset="body" className="grid min-w-0 gap-6 wrap-anywhere">
            <div className="grid gap-3">
                <TypographyPreset as="h1" preset="page-title">
                    {labels.title}
                </TypographyPreset>
                <p className="text-muted-foreground">{labels.intro}</p>
            </div>
            <form noValidate onSubmit={submitForm}>
                <div aria-busy={isSubmitting} className="grid gap-5">
                    <Field data-invalid={Boolean(errors.email)}>
                        <FieldLabel id={labelId} htmlFor={controlId}>
                            {labels.email}
                        </FieldLabel>
                        <Input
                            ref={(element) => {
                                emailField.ref(element)
                                emailRef.current = element
                            }}
                            aria-describedby={errors.email ? errorId : undefined}
                            aria-invalid={Boolean(errors.email)}
                            aria-labelledby={labelId}
                            aria-required="true"
                            autoCapitalize="none"
                            autoComplete="email"
                            id={controlId}
                            inputMode="email"
                            name={emailField.name}
                            readOnly={isSubmitting}
                            spellCheck={false}
                            type="text"
                            required
                            onBlur={(event) => {
                                void emailField.onBlur(event)
                            }}
                            onChange={(event) => {
                                void emailField.onChange(event)
                                setError(null)
                            }}
                        />
                        {errors.email ? (
                            <FieldError id={errorId} errors={[{ message: errors.email.message }]} />
                        ) : null}
                    </Field>
                    {error !== null ? (
                        <div className="grid gap-2" role="alert">
                            <p>
                                {
                                    {
                                        rate: labels.rateLimited,
                                        forbidden: labels.codeRequestForbidden,
                                        network: labels.networkError,
                                    }[error.kind]
                                }
                            </p>
                            {error.kind === 'rate' && error.retryAfter !== null ? (
                                <p>{labels.retryAfter.replace('{seconds}', error.retryAfter)}</p>
                            ) : null}
                        </div>
                    ) : null}
                    <Button className="w-full" loading={isSubmitting} type="submit">
                        {isSubmitting ? labels.submitting : labels.sendCode}
                    </Button>
                    {error?.kind === 'network' ? (
                        <Button
                            disabled={isSubmitting}
                            type="button"
                            variant="outline"
                            onClick={() => onContinue({ email: error.email, accepted: false })}
                        >
                            {labels.continueWithCode}
                        </Button>
                    ) : null}
                </div>
            </form>
        </TypographyPreset>
    )
}

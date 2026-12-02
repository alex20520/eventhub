'use client'

import type { Messages } from '#/i18n/messages'
import type { AuthCodeStep } from '#/modules/participant-session/auth/auth-email'
import type { CodeValues } from '#/modules/participant-session/auth/auth-validation'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button } from '@repo/core/button'
import { Field, FieldDescription, FieldError, FieldLabel } from '@repo/core/field'
import { Input } from '@repo/core/input'
import { useEffect, useId, useRef, useState } from 'react'
import { useForm } from 'react-hook-form'

import { requestParticipantEmailCode } from '#/modules/participant-session/auth/auth-email-code'
import { createCodeSchema } from '#/modules/participant-session/auth/auth-validation'

type ResendError =
    | { kind: 'forbidden' }
    | { kind: 'network' }
    | { kind: 'rate'; retryAfter: string | null }

export function AuthCode({
    labels,
    onChangeEmail,
    onVerified,
    step,
}: {
    labels: Messages['auth']
    step: AuthCodeStep
    onChangeEmail: () => void
    onVerified: () => Promise<void> | void
}) {
    // One lock covers verification and resend: a replacement must not race
    // verification of the previous code, or let a pending response change email.
    const requestPending = useRef(false)
    const titleRef = useRef<HTMLHeadingElement>(null)
    const codeRef = useRef<HTMLInputElement>(null)
    const [isResending, setIsResending] = useState(false)
    const [accepted, setAccepted] = useState(step.accepted)
    const [resendError, setResendError] = useState<ResendError | null>(null)

    useEffect(() => {
        titleRef.current?.focus()
    }, [])

    const {
        formState: { errors, isSubmitting },
        handleSubmit,
        register,
        reset,
        setError: setFieldError,
    } = useForm<CodeValues>({
        defaultValues: { code: '' },
        // Validation runs on change and submit only: the server verification
        // error must stay visible while focus moves to resend or change email,
        // so blur must not clear it. Editing or a new submit re-validates.
        mode: 'onChange',
        resolver: zodResolver(createCodeSchema(labels)),
    })

    const codeField = register('code')
    // Verification and resend both lock the field and every independent action.
    const isBusy = isSubmitting || isResending

    async function submitCode(value: CodeValues): Promise<void> {
        if (requestPending.current) {
            return
        }

        requestPending.current = true
        setResendError(null)

        let message = labels.verificationUnavailable

        try {
            const response = await fetch('/api/participant/sessions', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ email: step.email, code: value.code }),
                cache: 'no-store',
            })

            if (response.status === 201) {
                // This is the same-origin handler's public acknowledgement,
                // not the Identity credential response. The browser accepts
                // its HttpOnly cookie without client code accessing a token.
                const result: unknown = await response.json()

                if (
                    typeof result === 'object' &&
                    result !== null &&
                    'authenticated' in result &&
                    result.authenticated === true
                ) {
                    await onVerified()
                    return
                }
            }

            // Identity intentionally does not distinguish wrong, expired,
            // replaced or consumed codes. Never display upstream error text.
            if (response.status === 401 || response.status === 422) {
                message = labels.verificationError
            }
        } catch {
            // A lost or malformed response cannot confirm authentication.
        } finally {
            requestPending.current = false
        }

        setFieldError('code', { type: 'server', message })
        codeRef.current?.focus()
    }

    // The lock is checked before react-hook-form validation on purpose: running
    // validation for a submit that will not start a request would also run its
    // isSubmitting cycle, which unlocks the form while the request is pending.
    function submitForm(event: React.SubmitEvent<HTMLFormElement>): void {
        event.preventDefault()

        if (requestPending.current) {
            return
        }

        void handleSubmit(submitCode)(event)
    }

    async function resendCode(): Promise<void> {
        if (requestPending.current) {
            return
        }

        requestPending.current = true
        setIsResending(true)
        setResendError(null)

        try {
            const result = await requestParticipantEmailCode(step.email)

            if (result.status === 'accepted') {
                setAccepted(true)
                // A new request replaces the old code. Start with a clean field.
                reset()
                codeRef.current?.focus()
            } else if (result.status === 'forbidden') {
                setResendError({ kind: 'forbidden' })
            } else if (result.status === 'rate-limited') {
                setResendError({ kind: 'rate', retryAfter: result.retryAfter })
            } else {
                setAccepted(false)
                setResendError({ kind: 'network' })
            }
        } finally {
            requestPending.current = false
            setIsResending(false)
        }
    }

    function changeEmail(): void {
        if (requestPending.current) {
            return
        }

        onChangeEmail()
    }

    const reactId = useId().replaceAll(':', '')
    const controlId = `code-${reactId}`
    const descriptionId = `${controlId}-description`
    const errorId = `${controlId}-error`
    const labelId = `${controlId}-label`

    return (
        <section aria-labelledby="auth-code-title" className="grid min-w-0 gap-4">
            <h1 ref={titleRef} id="auth-code-title" className="font-display text-3xl" tabIndex={-1}>
                {labels.codeTitle}
            </h1>
            <p role="status">{accepted ? labels.accepted : labels.networkError}</p>
            <p className="font-semibold wrap-anywhere">{step.email}</p>
            <p className="text-sm text-muted-foreground">{labels.notAuthenticated}</p>
            <form noValidate onSubmit={submitForm}>
                <div aria-busy={isBusy} className="grid gap-5">
                    <Field data-invalid={Boolean(errors.code)}>
                        <FieldLabel id={labelId} htmlFor={controlId}>
                            {labels.code}
                        </FieldLabel>
                        <Input
                            ref={(element) => {
                                codeField.ref(element)
                                codeRef.current = element
                            }}
                            aria-describedby={`${descriptionId}${errors.code ? ` ${errorId}` : ''}`}
                            aria-invalid={Boolean(errors.code)}
                            aria-labelledby={labelId}
                            aria-required="true"
                            autoComplete="one-time-code"
                            id={controlId}
                            inputMode="numeric"
                            name={codeField.name}
                            readOnly={isBusy}
                            spellCheck={false}
                            type="text"
                            required
                            onBlur={(event) => {
                                void codeField.onBlur(event)
                            }}
                            onChange={(event) => {
                                void codeField.onChange(event)
                            }}
                        />
                        <FieldDescription id={descriptionId}>{labels.codeHint}</FieldDescription>
                        {errors.code ? (
                            <FieldError id={errorId} errors={[{ message: errors.code.message }]} />
                        ) : null}
                    </Field>
                    <Button
                        className="w-full"
                        disabled={isResending}
                        loading={isSubmitting}
                        type="submit"
                    >
                        {isSubmitting ? labels.verifying : labels.verifyCode}
                    </Button>
                    {resendError !== null ? (
                        <div className="grid gap-2 text-sm" role="alert">
                            <p>
                                {
                                    {
                                        rate: labels.rateLimited,
                                        forbidden: labels.codeRequestForbidden,
                                        network: labels.networkError,
                                    }[resendError.kind]
                                }
                            </p>
                            {resendError.kind === 'rate' && resendError.retryAfter !== null ? (
                                <p>
                                    {labels.retryAfter.replace('{seconds}', resendError.retryAfter)}
                                </p>
                            ) : null}
                        </div>
                    ) : null}
                    <Button
                        disabled={isSubmitting}
                        loading={isResending}
                        type="button"
                        variant="outline"
                        onClick={() => {
                            void resendCode()
                        }}
                    >
                        {isResending ? labels.resending : labels.resendCode}
                    </Button>
                    <Button disabled={isBusy} type="button" variant="ghost" onClick={changeEmail}>
                        {labels.changeEmail}
                    </Button>
                </div>
            </form>
        </section>
    )
}

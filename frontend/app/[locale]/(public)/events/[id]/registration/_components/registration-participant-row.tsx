'use client'

import type { RegistrationCreateRequest } from '@repo/api'
import type { FieldError, UseFormRegisterReturn, UseFormReturn } from 'react-hook-form'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Field, FieldError as FieldErrorMessage, FieldLabel, FieldSet } from '@repo/core/field'
import { Input } from '@repo/core/input'
import { TypographyPreset } from '@repo/core/typography'
import { useId } from 'react'

/**
 * One participant row. The form owns values and validation; this component wires its two RHF fields
 * and keeps the row-local keyboard and error display.
 */
export function RegistrationParticipantRow({
    disabled,
    emailReadOnly,
    form,
    index,
    labels,
    onInputRef,
    onRemove,
    onServerErrorClear,
    participant,
    participantCount,
    removable,
    serverEmailError,
}: {
    disabled: boolean
    emailReadOnly: boolean
    form: UseFormReturn<RegistrationCreateRequest>
    index: number
    labels: Messages['registration']
    participant: { email?: string; name?: string } | undefined
    participantCount: number
    removable: boolean
    serverEmailError: string | undefined
    onInputRef: (input: HTMLInputElement | null) => void
    onRemove: () => void
    onServerErrorClear: () => void
}) {
    const { errors, submitCount, touchedFields } = form.formState
    const headingId = useId()
    const number = String(index + 1)
    const namePath = `participants.${index}.name` as const
    const emailPath = `participants.${index}.email` as const
    const nameError = errors.participants?.[index]?.name
    const emailError: FieldError | undefined =
        errors.participants?.[index]?.email ??
        (serverEmailError !== undefined ? { type: 'server', message: serverEmailError } : undefined)
    const nameTouched = touchedFields.participants?.[index]?.name === true
    const emailTouched = touchedFields.participants?.[index]?.email === true
    const showNameError =
        nameError !== undefined && (nameTouched || participant?.name !== '' || submitCount > 0)
    const showEmailError =
        emailError !== undefined && (emailTouched || participant?.email !== '' || submitCount > 0)
    const nameField = form.register(namePath)
    const nameRegistration = {
        ...nameField,
        onBlur: async (event: Parameters<typeof nameField.onBlur>[0]) => {
            await nameField.onBlur(event)
            await form.trigger(namePath)
        },
    }
    const emailField = form.register(emailPath, {
        deps: Array.from(
            { length: participantCount },
            (_, i) => `participants.${i}.email` as const,
        ).filter((path) => path !== emailPath),
    })
    const emailRegistration = {
        ...emailField,
        onChange: async (event: Parameters<typeof emailField.onChange>[0]) => {
            onServerErrorClear()
            await emailField.onChange(event)
        },
        onBlur: async (event: Parameters<typeof emailField.onBlur>[0]) => {
            await emailField.onBlur(event)
            await form.trigger(emailPath)
        },
    }

    return (
        <FieldSet aria-labelledby={headingId} className={`
                min-w-0 gap-4 rounded-md border border-border bg-card p-4
                sm:p-6
            `}>
            <div className="flex min-h-7 items-center justify-between gap-3">
                <TypographyPreset
                    as="h3"
                    preset="label"
                    id={headingId}
                    className="flex min-w-0 items-center gap-3"
                >
                    <TypographyPreset
                        as="span"
                        preset="label"
                        aria-hidden="true"
                        className="grid size-7 shrink-0 place-items-center rounded-full bg-muted"
                    >
                        {number}
                    </TypographyPreset>
                    {labels.participant.replace('{number}', number)}
                </TypographyPreset>
                {removable && (
                    <Button
                        size="sm"
                        variant="ghost"
                        className="text-destructive"
                        type="button"
                        disabled={disabled}
                        aria-label={labels.remove.replace('{number}', number)}
                        onClick={onRemove}
                    >
                        {labels.removeShort}
                    </Button>
                )}
            </div>
            <div className={`
                grid min-w-0 items-start gap-4
                sm:grid-cols-2
            `}>
                <RegistrationTextField
                    registration={nameRegistration}
                    error={showNameError ? nameError : undefined}
                    label={labels.name}
                    autoComplete="name"
                    aria-required="true"
                    disabled={disabled}
                    required
                    onInputRef={onInputRef}
                />
                <RegistrationTextField
                    registration={emailRegistration}
                    error={showEmailError ? emailError : undefined}
                    label={labels.email}
                    readOnly={emailReadOnly}
                    autoCapitalize="none"
                    autoComplete="email"
                    inputMode="email"
                    spellCheck={false}
                    type="text"
                    aria-required="true"
                    disabled={disabled || emailReadOnly}
                    required
                />
            </div>
        </FieldSet>
    )
}

function RegistrationTextField({
    error,
    label,
    onInputRef,
    registration,
    ...inputProps
}: {
    error?: FieldError
    label: string
    registration: UseFormRegisterReturn
    onInputRef?: (input: HTMLInputElement | null) => void
} & Omit<React.ComponentProps<typeof Input>, 'id' | 'name' | 'value'>) {
    const inputId = `${useId().replaceAll(':', '')}-input`
    const errorId = `${inputId}-error`
    const hasError = error !== undefined

    return (
        <Field data-invalid={hasError} data-disabled={inputProps.disabled}>
            <FieldLabel htmlFor={inputId}>
                {label}
                <span aria-hidden="true" className="text-destructive">
                    *
                </span>
            </FieldLabel>
            <Input
                {...registration}
                {...inputProps}
                ref={(input) => {
                    registration.ref(input)
                    onInputRef?.(input)
                }}
                className="rounded-sm"
                id={inputId}
                aria-describedby={hasError ? errorId : undefined}
                aria-invalid={hasError}
            />
            <FieldErrorMessage id={errorId}>{error?.message}</FieldErrorMessage>
        </Field>
    )
}

'use client'

import type { RegistrationCreateRequest } from '@repo/api'
import type { FieldError, UseFormRegisterReturn, UseFormReturn } from 'react-hook-form'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import {
    Field,
    FieldError as FieldErrorMessage,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@repo/core/field'
import { Input } from '@repo/core/input'
import { useId } from 'react'

import { participantActionClassName } from '@/[locale]/(public)/events/[id]/registration/_components/registration-styles'

/**
 * One participant row. The form owns values and validation; this component wires its two RHF fields
 * and keeps the row-local keyboard and error display.
 */
export function RegistrationParticipantRow({
    disabled,
    form,
    index,
    labels,
    onInputRef,
    onRemove,
    onServerErrorClear,
    participant,
    removable,
    serverEmailError,
}: {
    disabled: boolean
    form: UseFormReturn<RegistrationCreateRequest>
    index: number
    labels: Messages['registration']
    participant: { email?: string; name?: string } | undefined
    removable: boolean
    serverEmailError: string | undefined
    onInputRef: (input: HTMLInputElement | null) => void
    onRemove: () => void
    onServerErrorClear: () => void
}) {
    const { errors, submitCount, touchedFields } = form.formState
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
    const emailField = form.register(emailPath)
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
        <FieldSet className="min-w-0 rounded-md border border-input p-4">
            <FieldLegend>{labels.participant.replace('{number}', number)}</FieldLegend>
            <div className={`
                grid min-w-0 gap-4
                sm:grid-cols-2
            `}>
                <RegistrationTextField
                    registration={nameRegistration}
                    error={showNameError ? nameError : undefined}
                    label={labels.name}
                    autoComplete="name"
                    className="min-h-28 min-w-0"
                    aria-required="true"
                    disabled={disabled}
                    required
                    onInputRef={onInputRef}
                />
                <RegistrationTextField
                    registration={emailRegistration}
                    error={showEmailError ? emailError : undefined}
                    label={labels.email}
                    autoCapitalize="none"
                    autoComplete="email"
                    className="min-h-28 min-w-0"
                    inputMode="email"
                    spellCheck={false}
                    type="text"
                    aria-required="true"
                    disabled={disabled}
                    required
                />
            </div>
            <Button
                className={participantActionClassName}
                disabled={!removable || disabled}
                type="button"
                variant="outline"
                onClick={onRemove}
            >
                {labels.remove.replace('{number}', number)}
            </Button>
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
            <FieldLabel htmlFor={inputId}>{label}</FieldLabel>
            <Input
                {...inputProps}
                {...registration}
                ref={(input) => {
                    registration.ref(input)
                    onInputRef?.(input)
                }}
                id={inputId}
                aria-describedby={hasError ? errorId : undefined}
                aria-invalid={hasError}
            />
            <FieldErrorMessage id={errorId}>{error?.message}</FieldErrorMessage>
        </Field>
    )
}

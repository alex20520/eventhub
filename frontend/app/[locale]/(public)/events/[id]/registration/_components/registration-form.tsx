'use client'

import type { RegistrationCreateRequest } from '@repo/api'

import type { Messages } from '#/i18n/messages'

import { zodResolver } from '@hookform/resolvers/zod'
import { Button } from '@repo/core/button'
import { FieldLegend, FieldSet } from '@repo/core/field'
import { Label } from '@repo/core/label'
import { RadioGroup, RadioGroupItem } from '@repo/core/radio-group'
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'

import { RegistrationCurrentState } from '@/[locale]/(public)/events/[id]/registration/_components/registration-current-state'
import { RegistrationParticipantRow } from '@/[locale]/(public)/events/[id]/registration/_components/registration-participant-row'
import {
    RegistrationActiveRecovery,
    RegistrationConflictNotice,
    RegistrationOtherEventNotice,
    RegistrationPendingRecovery,
} from '@/[locale]/(public)/events/[id]/registration/_components/registration-recovery'
import {
    RegistrationFailure,
    RegistrationStorageUnavailable,
    RegistrationSuccess,
} from '@/[locale]/(public)/events/[id]/registration/_components/registration-result'
import { participantActionClassName } from '@/[locale]/(public)/events/[id]/registration/_components/registration-styles'
import { createRegistrationFormSchema } from '@/[locale]/(public)/events/[id]/registration/_components/registration-validation'
import { useRegistrationOperation } from '@/[locale]/(public)/events/[id]/registration/_components/use-registration-operation'

type RegistrationMode = 'group' | 'self'
type PendingFocus = { id: string } | { last: true }

// oxlint-disable-next-line sonarjs/cognitive-complexity
export function RegistrationForm({
    eventId,
    initialMode = 'self',
    labels,
    locale = 'en',
}: {
    eventId: string
    initialMode?: RegistrationMode
    labels: Messages['registration']
    locale?: 'en' | 'ru'
}) {
    const modeId = useId()
    const [mode, setMode] = useState<RegistrationMode>(initialMode)
    const [serverEmailErrors, setServerEmailErrors] = useState<Record<string, string>>({})
    const nameInputs = useRef(new Map<string, HTMLInputElement>())
    const pendingFocus = useRef<PendingFocus | null>(null)
    const pendingClearIndex = useRef<number | null>(null)
    const previousEmails = useRef(new Map<string, string>())
    const addButton = useRef<HTMLButtonElement>(null)
    const registrationSchema = useMemo(() => createRegistrationFormSchema(labels), [labels])
    const form = useForm<RegistrationCreateRequest>({
        defaultValues: {
            eventId,
            participants: [{ name: '', email: '' }],
        },
        mode: 'onChange',
        reValidateMode: 'onChange',
        resolver: zodResolver(registrationSchema),
    })
    const { clearErrors, control, reset, setError, trigger } = form
    const { append, fields, remove } = useFieldArray({
        control,
        name: 'participants',
    })
    const watchedParticipants = useWatch({ control, name: 'participants' })
    const participants = useMemo(() => watchedParticipants ?? [], [watchedParticipants])
    const visibleBody = useMemo<RegistrationCreateRequest>(
        () => ({
            eventId,
            participants: participants.map((participant) => ({
                name: participant?.name ?? '',
                email: participant?.email ?? '',
            })),
        }),
        [eventId, participants],
    )
    const {
        acceptedStorageWarning,
        beginNewRegistration,
        captureSubmit,
        continueWithoutRecovery,
        cooldownSeconds,
        hasRetryError,
        hasUnresolvedOperation,
        isLocked,
        isSubmitCurrent,
        prepareSubmission,
        recoverPendingOperation,
        recoveryContext,
        recoveryMode,
        replayMatchesVisibleBody,
        restoreOriginalOperation,
        retryBlocked,
        retryPendingOperation,
        submission,
    } = useRegistrationOperation({
        eventId,
        initialMode,
        labels,
        locale,
        visibleBody,
        onFieldError: (index, message) => {
            const rowId = fields[index]?.id

            if (rowId !== undefined) {
                setServerEmailErrors((current) => ({
                    ...current,
                    [rowId]: message,
                }))
            }

            setError(`participants.${index}.email` as const, {
                type: 'server',
                message,
            })
        },
        onRestoreForm: (body) => {
            reset(body)
            setMode(body.participants.length > 1 ? 'group' : initialMode)
        },
    })

    useEffect(() => {
        const changedEmailPaths = fields.flatMap((field, index) => {
            const email = participants[index]?.email ?? ''
            const previousEmail = previousEmails.current.get(field.id)
            previousEmails.current.set(field.id, email)

            if (previousEmail === email || (previousEmail === undefined && email === '')) {
                return []
            }

            return [`participants.${index}.email` as const]
        })

        if (changedEmailPaths.length > 0) {
            const emailPaths = fields.map((_, index) => `participants.${index}.email` as const)
            clearErrors(changedEmailPaths)
            trigger(emailPaths)
                .then(() => {
                    for (const [index, field] of fields.entries()) {
                        if (changedEmailPaths.includes(`participants.${index}.email`)) {
                            continue
                        }

                        const message = serverEmailErrors[field.id]

                        if (message !== undefined) {
                            setError(`participants.${index}.email`, {
                                type: 'server',
                                message,
                            })
                        }
                    }
                })
                .catch(() => undefined)
        }
    }, [clearErrors, fields, participants, serverEmailErrors, setError, trigger])

    useLayoutEffect(() => {
        const focus = pendingFocus.current

        if (focus === null) {
            return
        }

        const targetId = 'last' in focus ? fields.at(-1)?.id : focus.id
        const clearIndex = pendingClearIndex.current

        if (clearIndex !== null) {
            clearErrors([
                `participants.${clearIndex}.name` as const,
                `participants.${clearIndex}.email` as const,
            ])
            pendingClearIndex.current = null
        }

        const target = targetId === undefined ? addButton.current : nameInputs.current.get(targetId)
        target?.focus()
        pendingFocus.current = null
    }, [clearErrors, fields])

    function addParticipant() {
        if (fields.length >= 5) {
            return
        }

        pendingFocus.current = { last: true }
        pendingClearIndex.current = fields.length
        append({ name: '', email: '' }, { shouldFocus: false })
    }

    function removeParticipant(index: number) {
        if (fields.length <= 1) {
            return
        }

        const targetId = fields[index + 1]?.id ?? fields[index - 1]?.id
        pendingFocus.current = targetId === undefined ? null : { id: targetId }
        remove(index)
    }

    function clearServerEmailError(rowId: string) {
        setServerEmailErrors((current) => {
            if (current[rowId] === undefined) {
                return current
            }

            return Object.fromEntries(Object.entries(current).filter(([id]) => id !== rowId))
        })
    }

    function handleAddParticipantKeyDown(event: React.KeyboardEvent<HTMLButtonElement>) {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return
        }

        event.preventDefault()
        addParticipant()
    }

    function handleAddParticipantMouseDown(event: React.MouseEvent<HTMLButtonElement>) {
        if (event.button !== 0) {
            return
        }

        event.preventDefault()
        addParticipant()
    }

    function handleAddParticipantClick(event: React.MouseEvent<HTMLButtonElement>) {
        if (event.detail === 0) {
            addParticipant()
        }
    }

    function submitRegistration(event: React.SubmitEvent<HTMLFormElement>) {
        event.preventDefault()
        event.stopPropagation()

        // The operation must be captured before async RHF validation can yield.
        const guard = captureSubmit()

        form.handleSubmit(async (value) => {
            if (!isSubmitCurrent(guard)) {
                return
            }

            const body: RegistrationCreateRequest = {
                eventId: value.eventId,
                participants: value.participants.map((participant) => ({
                    name: participant.name,
                    email: participant.email,
                })),
            }

            await prepareSubmission(body)
        })(event).catch(() => undefined)
    }

    const recoveryHref =
        recoveryContext === null
            ? null
            : `/${locale}/events/${encodeURIComponent(recoveryContext.eventId)}/registration`

    const isSubmitDisabled =
        isLocked ||
        hasUnresolvedOperation ||
        submission.status === 'success' ||
        (submission.status === 'error' &&
            (submission.error.disposition === 'unknown' ||
                submission.error.disposition === 'rate-limited'))

    if (submission.status === 'owner-changed') {
        return <p role="alert">{labels.ownerChanged}</p>
    }

    let currentGroupId: string | null = null

    if (recoveryMode === 'accepted' && recoveryContext?.status === 'accepted') {
        currentGroupId = recoveryContext.groupId
    } else if (submission.status === 'success' && submission.recovered) {
        currentGroupId = submission.response.groupId
    }

    if (currentGroupId !== null) {
        return (
            <RegistrationCurrentState
                key={currentGroupId}
                eventId={eventId}
                groupId={currentGroupId}
                labels={labels}
                locale={locale}
                storageUnavailable={acceptedStorageWarning}
                onStartNew={beginNewRegistration}
            />
        )
    }

    if (recoveryMode === 'other-event' && recoveryHref !== null) {
        return <RegistrationOtherEventNotice href={recoveryHref} labels={labels} />
    }

    return (
        <form
            aria-label={labels.title}
            className="grid min-w-0 gap-6 wrap-anywhere"
            noValidate
            onSubmit={submitRegistration}
        >
            {recoveryMode === 'available' && recoveryContext?.status === 'pending' ? (
                <RegistrationPendingRecovery
                    cooldownSeconds={cooldownSeconds}
                    hasRetryError={hasRetryError}
                    labels={labels}
                    onRecover={recoverPendingOperation}
                />
            ) : null}
            {recoveryMode === 'conflict' ? (
                <RegistrationConflictNotice
                    canRecover={recoveryContext?.status === 'conflict'}
                    labels={labels}
                    onRecover={recoverPendingOperation}
                    onStartNew={beginNewRegistration}
                />
            ) : null}
            {recoveryMode === 'active' ? (
                <RegistrationActiveRecovery
                    cooldownSeconds={cooldownSeconds}
                    hasRetryError={hasRetryError}
                    labels={labels}
                    replayMatchesVisibleBody={replayMatchesVisibleBody}
                    submitting={submission.status === 'submitting'}
                    onRestore={restoreOriginalOperation}
                    onRetry={() => {
                        retryPendingOperation().catch(() => undefined)
                    }}
                />
            ) : null}
            <FieldSet className="min-w-0">
                <FieldLegend>{labels.mode}</FieldLegend>
                <RadioGroup
                    aria-label={labels.mode}
                    value={mode}
                    onValueChange={(value) => {
                        if (value === 'group') {
                            setMode('group')
                        } else if (value === 'self' && fields.length === 1) {
                            setMode('self')
                        }
                    }}
                >
                    {(['self', 'group'] as const).map((value) => (
                        <div key={value} className="flex min-w-0 items-start gap-3">
                            <RadioGroupItem
                                aria-describedby={
                                    value === 'self' && fields.length > 1
                                        ? `${modeId}-hint`
                                        : undefined
                                }
                                disabled={isLocked || (value === 'self' && fields.length > 1)}
                                id={`${modeId}-${value}`}
                                value={value}
                            />
                            <Label className="min-w-0 leading-snug" htmlFor={`${modeId}-${value}`}>
                                {labels[value]}
                            </Label>
                        </div>
                    ))}
                </RadioGroup>
                <p className="text-sm text-muted-foreground">
                    {mode === 'group' ? labels.groupHint : labels.selfHint}
                </p>
                {fields.length > 1 ? (
                    <p className="text-sm text-muted-foreground" id={`${modeId}-hint`}>
                        {labels.selfUnavailable}
                    </p>
                ) : null}
            </FieldSet>
            <p role="status">{labels.count.replace('{count}', String(fields.length))}</p>
            <div className="grid min-w-0 gap-5">
                {fields.map((field, index) => (
                    <RegistrationParticipantRow
                        key={field.id}
                        disabled={isLocked}
                        form={form}
                        index={index}
                        labels={labels}
                        participant={participants[index]}
                        removable={fields.length > 1}
                        serverEmailError={serverEmailErrors[field.id]}
                        onInputRef={(input) => {
                            if (input === null) {
                                nameInputs.current.delete(field.id)
                            } else {
                                nameInputs.current.set(field.id, input)
                            }
                        }}
                        onRemove={() => removeParticipant(index)}
                        onServerErrorClear={() => clearServerEmailError(field.id)}
                    />
                ))}
            </div>
            {mode === 'group' ? (
                <Button
                    ref={addButton}
                    className={participantActionClassName}
                    disabled={fields.length >= 5 || isLocked}
                    type="button"
                    variant="outline"
                    onClick={handleAddParticipantClick}
                    onKeyDown={handleAddParticipantKeyDown}
                    onMouseDown={handleAddParticipantMouseDown}
                >
                    {labels.add}
                </Button>
            ) : null}
            <p className="text-sm text-muted-foreground">
                {fields.length >= 5 ? labels.limit : labels.minimum}
            </p>
            {submission.status === 'storage-unavailable' ? (
                <RegistrationStorageUnavailable
                    labels={labels}
                    onContinue={() => {
                        continueWithoutRecovery().catch(() => undefined)
                    }}
                />
            ) : null}
            {submission.status === 'error' ? (
                <RegistrationFailure
                    cooldownSeconds={cooldownSeconds}
                    error={submission.error}
                    labels={labels}
                    replayMatchesVisibleBody={replayMatchesVisibleBody}
                    retryBlocked={retryBlocked}
                    onRestore={restoreOriginalOperation}
                    onRetry={() => {
                        retryPendingOperation().catch(() => undefined)
                    }}
                />
            ) : null}
            {submission.status === 'success' ? (
                <>
                    <RegistrationSuccess
                        labels={labels}
                        response={submission.response}
                        httpStatus={submission.httpStatus}
                    />
                    {acceptedStorageWarning ? (
                        <p role="alert">{labels.acceptedStorageUnavailable}</p>
                    ) : null}
                </>
            ) : null}
            <Button disabled={isSubmitDisabled} type="submit">
                {submission.status === 'submitting' ? labels.submitting : labels.submit}
            </Button>
        </form>
    )
}

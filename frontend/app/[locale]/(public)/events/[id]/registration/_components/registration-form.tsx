'use client'

import type { RegistrationCreateRequest } from '@repo/api'

import type { Messages } from '#/i18n/messages'

import { zodResolver } from '@hookform/resolvers/zod'
import { Badge } from '@repo/core/badge'
import { Button } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { Checkbox } from '@repo/core/checkbox'
import { FieldLegend, FieldSet } from '@repo/core/field'
import { Label } from '@repo/core/label'
import { RadioGroup, RadioGroupItem } from '@repo/core/radio-group'
import { Info, UserRound, UsersRound } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { useEffect, useId, useLayoutEffect, useMemo, useRef, useState } from 'react'
import { useFieldArray, useForm, useWatch } from 'react-hook-form'

import { eventPrice } from '#/modules/events/price'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { formatDateTime, getCalendarDateParts } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { useOwnEventBooking } from '@/[locale]/(public)/events/[id]/_components/use-own-event-booking'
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
    summary,
}: {
    eventId: string
    initialMode?: RegistrationMode
    labels: Messages['registration']
    locale?: 'en' | 'ru'
    summary?: {
        title: string
        startsAt: string
        timezone: string
        city?: string
        amountMinor: string | number
        currency: string | null
    }
}) {
    const router = useRouter()
    const redirectedGroup = useRef<string | null>(null)
    const { email: sessionEmail } = useParticipantSession()
    const { ownBooking } = useOwnEventBooking(eventId, locale)
    const hasOwnSeat = ownBooking.status === 'confirmed' || ownBooking.status === 'pending_payment'
    const modeId = useId()
    const [consent, setConsent] = useState(true)
    const [mode, setMode] = useState<RegistrationMode>(initialMode)
    const [serverEmailErrors, setServerEmailErrors] = useState<Record<string, string>>({})
    const nameInputs = useRef(new Map<string, HTMLInputElement>())
    const pendingFocus = useRef<PendingFocus | null>(null)
    const pendingClearIndex = useRef<number | null>(null)
    const addButton = useRef<HTMLButtonElement>(null)
    const registrationSchema = useMemo(() => createRegistrationFormSchema(labels), [labels])
    const form = useForm<RegistrationCreateRequest>({
        defaultValues: {
            eventId,
            participants: [{ name: '', email: initialMode === 'self' ? (sessionEmail ?? '') : '' }],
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
            registrationMode: mode,
            participants: participants.map((participant) => ({
                name: participant?.name ?? '',
                email: participant?.email ?? '',
            })),
        }),
        [eventId, mode, participants],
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
            const first = body.participants[0]

            if (body.participants.length === 1 && first?.name === '' && first.email === '') {
                const nextMode = hasOwnSeat ? 'group' : initialMode
                reset({
                    eventId,
                    participants: [
                        { name: '', email: nextMode === 'self' ? (sessionEmail ?? '') : '' },
                    ],
                })
                setMode(nextMode)
                return
            }

            reset(body)
            void trigger(
                body.participants.map((_, index) => `participants.${index}.email` as const),
            )
            setMode(
                body.registrationMode ??
                    (body.participants.length > 1 || body.participants[0]?.email !== sessionEmail
                        ? 'group'
                        : initialMode),
            )
        },
    })

    const selfUnavailable = ownBooking.status !== 'none' || fields.length > 1
    const selfHint =
        ownBooking.status === 'confirmed'
            ? labels.selfRegistered
            : ownBooking.status === 'pending_payment'
              ? labels.selfReserved
              : ownBooking.status === 'error'
                ? labels.selfCheckFailed
                : ownBooking.status === 'loading'
                  ? labels.selfChecking
                  : fields.length > 1
                    ? labels.selfUnavailable
                    : null

    useLayoutEffect(() => {
        if (hasOwnSeat && mode === 'self' && !isLocked && !hasUnresolvedOperation) {
            reset({ eventId, participants: [{ name: '', email: '' }] })
            setMode('group')
        }
    }, [eventId, hasOwnSeat, hasUnresolvedOperation, isLocked, mode, reset])

    useEffect(() => {
        if (submission.status !== 'success' || submission.recovered) {
            return
        }
        const { amountMinor, groupId, holdExpiresAt } = submission.response
        if (redirectedGroup.current === groupId) {
            return
        }
        redirectedGroup.current = groupId
        const checkout = holdExpiresAt !== null && BigInt(amountMinor) > 0n
        router.replace(
            checkout
                ? `/${locale}/event-registrations/${encodeURIComponent(groupId)}/checkout`
                : `/${locale}/cabinet/event-registrations/${encodeURIComponent(groupId)}`,
        )
        if (!checkout) {
            router.refresh()
        }
    }, [submission, locale, router])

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
        void trigger(
            form.getValues('participants').map((_, i) => `participants.${i}.email` as const),
        )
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
        if (!consent || (mode === 'self' && selfUnavailable)) {
            return
        }

        // The operation must be captured before async RHF validation can yield.
        const guard = captureSubmit()

        form.handleSubmit(async (value) => {
            if (!isSubmitCurrent(guard)) {
                return
            }

            const body: RegistrationCreateRequest = {
                eventId: value.eventId,
                registrationMode: mode,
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
        (mode === 'self' && selfUnavailable) ||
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

    const start = summary && new Date(summary.startsAt)
    const date = summary && start && getCalendarDateParts(start, locale, summary.timezone)
    const total =
        summary &&
        eventPrice(
            {
                ...summary,
                amountMinor: String(BigInt(summary.amountMinor) * BigInt(fields.length)),
            },
            locale,
        )
    const paid = summary && BigInt(summary.amountMinor) > 0n
    return (
        <div
            className="
            grid min-w-0 items-start gap-8
            lg:grid-cols-[minmax(0,1fr)_340px]
        "
        >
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
                    <FieldLegend
                        className="
                        font-bold
                        data-[variant=legend]:text-lg
                    "
                    >
                        {labels.mode}
                    </FieldLegend>
                    <RadioGroup
                        className="
                            grid-cols-1
                            sm:grid-cols-2
                        "
                        aria-label={labels.mode}
                        value={mode}
                        onValueChange={(value) => {
                            if (value === 'group') {
                                setMode('group')
                            } else if (value === 'self' && !selfUnavailable) {
                                if (fields[0]) {
                                    clearServerEmailError(fields[0].id)
                                }
                                form.setValue('participants.0.email', sessionEmail ?? '', {
                                    shouldValidate: true,
                                })
                                setMode('self')
                            }
                        }}
                    >
                        {(['self', 'group'] as const).map((value) => (
                            <div key={value} className="relative min-w-0">
                                <RadioGroupItem
                                    className="
                                        sr-only
                                        after:hidden
                                    "
                                    aria-describedby={
                                        value === 'self' && selfUnavailable
                                            ? `${modeId}-hint`
                                            : undefined
                                    }
                                    disabled={isLocked || (value === 'self' && selfUnavailable)}
                                    id={`${modeId}-${value}`}
                                    value={value}
                                />
                                <Label
                                    className="
                                        flex min-h-[68px] w-full cursor-pointer items-center gap-3
                                        rounded-md border border-input bg-card px-4 font-bold
                                        peer-focus-visible:outline-2
                                        peer-focus-visible:outline-offset-2
                                        peer-focus-visible:outline-ring
                                        peer-data-checked:border-primary
                                        peer-data-checked:bg-primary/10 peer-data-checked:ring-1
                                        peer-data-checked:ring-primary peer-data-checked:ring-inset
                                        peer-data-disabled:cursor-not-allowed
                                        peer-data-disabled:opacity-50
                                    "
                                    htmlFor={`${modeId}-${value}`}
                                >
                                    {value === 'self' ? (
                                        <UserRound size={18} aria-hidden="true" />
                                    ) : (
                                        <UsersRound size={18} aria-hidden="true" />
                                    )}
                                    {labels[value]}
                                </Label>
                            </div>
                        ))}
                    </RadioGroup>
                    <p className="text-sm text-muted-foreground">
                        {mode === 'group' ? labels.groupHint : labels.selfHint}
                    </p>
                    {selfHint ? (
                        <p className="text-sm text-muted-foreground" id={`${modeId}-hint`}>
                            {selfHint}
                            {ownBooking.status === 'error' && (
                                <Button
                                    type="button"
                                    variant="link"
                                    size="sm"
                                    onClick={ownBooking.retry}
                                >
                                    {labels.retrySelfCheck}
                                </Button>
                            )}
                        </p>
                    ) : null}
                </FieldSet>
                <div className="grid min-w-0 gap-3.5">
                    <div className="flex items-center justify-between">
                        <h2 className="text-lg font-bold">{labels.attendees}</h2>
                        {mode === 'group' && (
                            <Badge variant="outline" role="status">
                                <span className="sr-only">
                                    {labels.count.replace('{count}', String(fields.length))}
                                </span>
                                <span aria-hidden="true">{fields.length} / 5</span>
                            </Badge>
                        )}
                    </div>
                    {fields.map((field, index) => (
                        <RegistrationParticipantRow
                            key={field.id}
                            disabled={isLocked}
                            form={form}
                            index={index}
                            labels={labels}
                            participant={participants[index]}
                            participantCount={fields.length}
                            emailReadOnly={mode === 'self'}
                            removable={index > 0}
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
                <div className="grid gap-5 border-t border-border pt-5">
                    <Label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={consent}
                            disabled={isLocked}
                            onCheckedChange={setConsent}
                        />
                        {labels.consent}
                    </Label>
                    <Button
                        size="lg"
                        loading={submission.status === 'submitting'}
                        disabled={isSubmitDisabled || !consent}
                        type="submit"
                    >
                        {submission.status === 'submitting'
                            ? labels.submitting
                            : paid
                              ? `${labels.payAction} · ${total}`
                              : summary
                                ? labels.freeAction
                                : labels.submit}
                    </Button>
                    <p className="flex justify-center gap-2 text-xs text-muted-foreground">
                        <Info aria-hidden="true" className="size-4 shrink-0" />
                        {labels.atomicNote}
                    </p>
                </div>
            </form>
            {summary && date && start && (
                <Card
                    role="complementary"
                    aria-label={labels.summaryTitle}
                    className="
                        grid gap-4 p-6
                        lg:sticky lg:top-[100px] lg:self-start
                    "
                >
                    <h2
                        className="
                        flex items-center gap-2 text-xs font-bold tracking-widest uppercase
                        before:h-px before:w-5 before:bg-primary
                    "
                    >
                        {labels.summaryTitle}
                    </h2>
                    <div className="flex gap-3">
                        <div
                            className="
                            grid shrink-0 place-content-center gap-1 rounded-sm bg-primary/10 p-2
                            text-center text-primary
                        "
                        >
                            <span className="font-display text-2xl leading-none">{date.day}</span>
                            <span className="text-xs font-bold uppercase">{date.month}</span>
                        </div>
                        <div className="grid gap-1">
                            <strong>{summary.title}</strong>
                            <time
                                className="text-xs text-muted-foreground"
                                dateTime={summary.startsAt}
                            >
                                {formatDateTime(start, locale, summary.timezone)} ·{' '}
                                {formatTimezoneLabel(summary.timezone, start, locale)}
                            </time>
                            {summary.city && (
                                <span className="text-xs text-muted-foreground">
                                    {summary.city}
                                </span>
                            )}
                        </div>
                    </div>
                    <dl className="grid gap-3 text-sm">
                        <div className="flex justify-between">
                            <dt>{labels.summaryCount}</dt>
                            <dd>{fields.length}</dd>
                        </div>
                        <div className="flex justify-between">
                            <dt>{labels.perPerson}</dt>
                            <dd>{eventPrice(summary, locale)}</dd>
                        </div>
                        <div className="flex justify-between border-t border-border pt-3">
                            <dt>{labels.total}</dt>
                            <dd className="font-bold">{total}</dd>
                        </div>
                    </dl>
                    <p className="border-t border-border pt-4 text-xs text-muted-foreground">
                        {labels.fixedPrice}
                    </p>
                </Card>
            )}
        </div>
    )
}

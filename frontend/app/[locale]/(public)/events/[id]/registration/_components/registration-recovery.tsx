'use client'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import Link from 'next/link'

/** Stored outcome of this event. No participant data is rendered. */
export function RegistrationAcceptedNotice({
    groupId,
    labels,
    onStartNew,
    storageUnavailable,
}: {
    groupId: string
    labels: Messages['registration']
    storageUnavailable: boolean
    onStartNew: () => void
}) {
    return (
        <section aria-label={labels.successTitle} className="grid gap-3" role="status">
            <h2 className="font-display text-xl">{labels.successTitle}</h2>
            <p>{labels.recoveryAccepted}</p>
            <p>
                {labels.groupId}: <code>{groupId}</code>
            </p>
            {storageUnavailable ? <p role="alert">{labels.acceptedStorageUnavailable}</p> : null}
            <Button type="button" variant="outline" onClick={onStartNew}>
                {labels.startNewRegistration}
            </Button>
        </section>
    )
}

/** The saved operation belongs to another event: only offer the way back. */
export function RegistrationOtherEventNotice({
    href,
    labels,
}: {
    href: string
    labels: Messages['registration']
}) {
    return (
        <section aria-label={labels.recoveryOtherEvent} className="grid gap-3" role="alert">
            <p>{labels.recoveryOtherEvent}</p>
            <Link className="w-fit text-primary underline" href={href}>
                {labels.recoverOperation}
            </Link>
        </section>
    )
}

/** A pending operation is restored on this event but not replayed automatically. */
export function RegistrationPendingRecovery({
    cooldownSeconds,
    hasRetryError,
    labels,
    onRecover,
}: {
    cooldownSeconds: number
    hasRetryError: boolean
    labels: Messages['registration']
    onRecover: () => void
}) {
    return (
        <section aria-label={labels.recoveryPending} className="grid gap-3" role="alert">
            <p>{labels.recoveryPending}</p>
            {cooldownSeconds > 0 && !hasRetryError ? (
                <p role="status">
                    {labels.retryAfter.replace('{seconds}', String(cooldownSeconds))}
                </p>
            ) : null}
            <Button type="button" onClick={onRecover}>
                {labels.recoverOperation}
            </Button>
        </section>
    )
}

/** The key was already used with a different body. Start over or inspect the body. */
export function RegistrationConflictNotice({
    canRecover,
    labels,
    onRecover,
    onStartNew,
}: {
    canRecover: boolean
    labels: Messages['registration']
    onRecover: () => void
    onStartNew: () => void
}) {
    return (
        <section aria-label={labels.idempotencyConflict} className="grid gap-3" role="status">
            <p>{labels.idempotencyConflict}</p>
            {canRecover ? (
                <Button type="button" variant="outline" onClick={onRecover}>
                    {labels.recoverOperation}
                </Button>
            ) : null}
            <Button type="button" onClick={onStartNew}>
                {labels.startNewRegistration}
            </Button>
        </section>
    )
}

/**
 * A recovered operation is editable, but only the unchanged body may be sent again with the saved
 * key.
 */
export function RegistrationActiveRecovery({
    cooldownSeconds,
    hasRetryError,
    labels,
    onRestore,
    onRetry,
    replayMatchesVisibleBody,
    submitting,
}: {
    cooldownSeconds: number
    hasRetryError: boolean
    labels: Messages['registration']
    replayMatchesVisibleBody: boolean
    submitting: boolean
    onRestore: () => void
    onRetry: () => void
}) {
    return (
        <section aria-label={labels.recoveryOriginal} className="grid gap-3" role="status">
            <p>{replayMatchesVisibleBody ? labels.recoveryOriginal : labels.recoveryChanged}</p>
            {!replayMatchesVisibleBody ? (
                <Button type="button" variant="outline" onClick={onRestore}>
                    {labels.recoveryRestore}
                </Button>
            ) : null}
            {cooldownSeconds > 0 && !hasRetryError ? (
                <p role="status">
                    {labels.retryAfter.replace('{seconds}', String(cooldownSeconds))}
                </p>
            ) : null}
            {!hasRetryError ? (
                <Button
                    disabled={!replayMatchesVisibleBody || cooldownSeconds > 0 || submitting}
                    type="button"
                    onClick={onRetry}
                >
                    {labels.retrySubmission}
                </Button>
            ) : null}
        </section>
    )
}

'use client'

import type { Messages } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { TypographyPreset } from '@repo/core/typography'
import Link from 'next/link'

/** The saved operation belongs to another event: only offer the way back. */
export function RegistrationOtherEventNotice({
    href,
    labels,
}: {
    href: string
    labels: Messages['registration']
}) {
    return (
        <TypographyPreset
            as="section"
            preset="body"
            aria-label={labels.recoveryOtherEvent}
            className="grid gap-3 wrap-anywhere"
            role="alert"
        >
            <p>{labels.recoveryOtherEvent}</p>
            <Link className="w-fit text-primary underline" href={href}>
                {labels.recoverOperation}
            </Link>
        </TypographyPreset>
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
        <TypographyPreset
            as="section"
            preset="body"
            aria-label={labels.recoveryPending}
            className="grid gap-3 wrap-anywhere"
            role="alert"
        >
            <p>{labels.recoveryPending}</p>
            {cooldownSeconds > 0 && !hasRetryError ? (
                <p role="status">
                    {labels.retryAfter.replace('{seconds}', String(cooldownSeconds))}
                </p>
            ) : null}
            <Button type="button" onClick={onRecover}>
                {labels.recoverOperation}
            </Button>
        </TypographyPreset>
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
        <TypographyPreset
            as="section"
            preset="body"
            aria-label={labels.idempotencyConflict}
            className="grid gap-3 wrap-anywhere"
            role="status"
        >
            <p>{labels.idempotencyConflict}</p>
            {canRecover ? (
                <Button type="button" variant="outline" onClick={onRecover}>
                    {labels.recoverOperation}
                </Button>
            ) : null}
            <Button type="button" onClick={onStartNew}>
                {labels.startNewRegistration}
            </Button>
        </TypographyPreset>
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
        <TypographyPreset
            as="section"
            preset="body"
            aria-label={labels.recoveryOriginal}
            className="grid gap-3 wrap-anywhere"
            role="status"
        >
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
        </TypographyPreset>
    )
}

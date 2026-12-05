'use client'

import type {
    CancellationConsequence,
    CancelRegistrationResponse,
    MyRegistrationItem,
} from '@repo/api'
import type { ComponentProps, ReactNode, RefObject } from 'react'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@repo/core/dialog'
import { typographyPresetVariants } from '@repo/core/typography'
import { useQueryClient } from '@tanstack/react-query'
import { X } from 'lucide-react'
import { useContext, useEffect, useEffectEvent, useLayoutEffect, useRef, useState } from 'react'

import { Notice } from '#/components/eventhub/notice'
import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { invalidateRegistrationQueries } from '#/modules/participant-session/query-keys'
import {
    ParticipantSessionContext,
    useParticipantSession,
} from '#/modules/participant-session/session-context'
import { cancellationAnnouncement } from '#/modules/registration/cancellation/announcement'
import { CabinetCancellationResult } from '#/modules/registration/cancellation/result'
import { useCabinetCancellation } from '#/modules/registration/cancellation/use-cancellation'
import { useCabinetCancellationPreview } from '#/modules/registration/cancellation/use-preview'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'

export interface CancellationProps {
    allowed?: boolean
    locale: Locale
    readPreview?: Parameters<typeof useCabinetCancellationPreview>[2]
    readRecovery?: Parameters<typeof useCabinetCancellation>[2]
    registrationId: string
    scope?: 'admin' | 'cabinet'
    triggerProps?: Pick<
        ComponentProps<typeof Button>,
        'aria-label' | 'className' | 'size' | 'variant'
    >
    onAccepted?: (result: CancelRegistrationResponse) => void
    renderDetails?: (item: MyRegistrationItem) => ReactNode
}

export function CabinetCancellation(props: CancellationProps) {
    const session = useContext(ParticipantSessionContext)
    const [open, setOpen] = useState(false)

    if (session === null) {
        return null
    }

    return (
        <CancellationDialog
            key={`${session?.ownerUserId ?? 'unverified'}:${props.locale}:${props.registrationId}`}
            {...props}
            open={open}
            onOpenChange={setOpen}
        />
    )
}

function CancellationDialog(
    props: CancellationProps & { open: boolean; onOpenChange: (open: boolean) => void },
) {
    const client = useQueryClient()
    const { ownerUserId } = useParticipantSession()
    const labels = getMessages(props.locale).cabinet.cancellationPreview
    const resultText = getMessages(props.locale).cabinet.cancellationResult
    const operation = useCabinetCancellation(props.registrationId, props.locale, props.readRecovery)
    const acceptedNotified = useRef(false)
    const notifyAccepted = useEffectEvent(() => {
        if (operation.state.status !== 'accepted') {
            return
        }

        void invalidateRegistrationQueries(
            client,
            ownerUserId,
            operation.state.result.cancellation.groupId,
            undefined,
            props.registrationId,
        )
        props.onOpenChange(false)
        props.onAccepted?.(operation.state.result)
    })
    useEffect(() => {
        if (operation.state.status !== 'accepted' || operation.busy || acceptedNotified.current) {
            return
        }

        acceptedNotified.current = true
        notifyAccepted()
    }, [operation.busy, operation.state.status])
    const previewTitle = props.scope === 'admin' ? labels.adminTitle : labels.title
    const title =
        operation.state.status === 'accepted'
            ? getMessages(props.locale).status.states.bookingCancelled
            : previewTitle
    const started = operation.state.status !== 'idle'
    const closeRef = useRef<HTMLButtonElement>(null)
    const triggerRef = useRef<HTMLButtonElement>(null)
    const announcementRef = useRef<HTMLParagraphElement>(null)
    const focusedRef = useRef<HTMLElement | null>(null)

    useLayoutEffect(() => {
        const focused = focusedRef.current

        // Подтверждение и повтор могут исчезнуть; сохраняем фокус на доступном действии.
        if (
            props.open &&
            focused !== null &&
            (!focused.isConnected || focused.matches(':disabled'))
        ) {
            closeRef.current?.focus({ preventScroll: true })
        }
    })

    if (props.allowed === false && !started) {
        return null
    }

    return (
        <>
            <Dialog open={props.open} onOpenChange={props.onOpenChange}>
                {operation.state.status !== 'accepted' &&
                    operation.details?.status !== 'cancelled' && (
                        <DialogTrigger
                            ref={triggerRef}
                            render={
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="min-w-0 whitespace-normal"
                                    {...props.triggerProps}
                                />
                            }
                        >
                            {started ? resultText.open : labels.open}
                        </DialogTrigger>
                    )}
                <DialogContent
                    showCloseButton={false}
                    className="block max-h-[min(88dvh,760px)] max-w-[500px] min-w-0 wrap-anywhere"
                    overlayClassName="supports-backdrop-filter:backdrop-blur-none"
                    initialFocus={closeRef}
                    finalFocus={() =>
                        triggerRef.current?.isConnected && !triggerRef.current.disabled
                            ? triggerRef.current
                            : announcementRef.current
                    }
                    onFocusCapture={(event) => {
                        focusedRef.current = event.target
                    }}
                >
                    <div className="mb-4 flex items-start justify-between gap-4">
                        <DialogTitle>{title}</DialogTitle>
                        <DialogClose
                            ref={started ? closeRef : undefined}
                            aria-label={resultText.close}
                            render={<Button type="button" variant="outline" size="icon" className={`
                                size-11 rounded-full border-border p-0 shadow-none
                                dark:bg-card
                            `} />}
                        >
                            <X aria-hidden="true" className="size-5" strokeWidth={1.8} />
                        </DialogClose>
                    </div>
                    <DialogDescription className="sr-only">
                        {started ? resultText.description : labels.description}
                    </DialogDescription>
                    {!operation.storageAvailable ? (
                        <p role="alert">{resultText.storageUnavailable}</p>
                    ) : null}
                    {props.open ? (
                        started ? (
                            <CabinetCancellationResult
                                operation={operation}
                                locale={props.locale}
                                renderDetails={props.renderDetails}
                            />
                        ) : (
                            <CancellationPreview
                                {...props}
                                closeRef={closeRef}
                                onConfirm={operation.handleConfirm}
                                onRetry={() => closeRef.current?.focus({ preventScroll: true })}
                            />
                        )
                    ) : null}
                </DialogContent>
            </Dialog>
            <p
                ref={announcementRef}
                tabIndex={-1}
                role="status"
                aria-label={resultText.announcement}
                aria-live={props.open ? 'off' : 'polite'}
                aria-atomic="true"
                aria-hidden={props.open || undefined}
                className={operation.state.status === 'accepted' ? 'sr-only' : `
                        sr-only
                        focus:not-sr-only
                    `}
            >
                {props.open ? '' : cancellationAnnouncement(operation.state.status, props.locale)}
            </p>
        </>
    )
}

function CancellationPreview({
    closeRef,
    locale,
    onConfirm,
    onRetry,
    readPreview,
    registrationId,
    scope,
}: CancellationProps & {
    closeRef: RefObject<HTMLButtonElement | null>
    onConfirm: () => Promise<void>
    onRetry: () => void
}) {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationPreview
    const query = useCabinetCancellationPreview(registrationId, locale, readPreview, scope)

    const pending = query.isPending || query.isFetching
    const failed = query.isError && !pending
    const item = query.isSuccess && !pending ? query.data : null
    const readMessage = failed ? text.failed : labels.unavailable
    const contentMessage = item === null ? readMessage : text.ready
    const announcement = pending ? text.loading : contentMessage
    const canConfirm =
        item !== null &&
        item.actions.cancel.allowed &&
        item.actions.cancel.financialConsequence !== null

    function retry() {
        onRetry()
        query.refetch().catch(() => undefined)
    }

    return (
        <div className="grid gap-3">
            <p
                role={failed ? 'alert' : 'status'}
                aria-live={failed ? 'assertive' : 'polite'}
                aria-atomic="true"
                className={item === null ? undefined : 'sr-only'}
            >
                {announcement}
            </p>
            {failed ? (
                <Button
                    type="button"
                    variant="outline"
                    className="min-w-0 whitespace-normal"
                    onClick={retry}
                >
                    {labels.retryRead}
                </Button>
            ) : null}
            {item === null ? null : (
                <CancellationConsequences item={item} locale={locale} scope={scope} />
            )}
            <div className={`
                mt-3 flex flex-col-reverse justify-end gap-3
                md:flex-row
            `}>
                <DialogClose
                    ref={closeRef}
                    render={<Button type="button" variant="outline" className={`
                        min-w-0 whitespace-normal
                        dark:bg-card
                    `} />}
                >
                    {text.keep}
                </DialogClose>
                <Button
                    type="button"
                    variant="destructive"
                    className="min-w-0 whitespace-normal"
                    disabled={!canConfirm}
                    onClick={() => {
                        if (canConfirm) {
                            void onConfirm()
                        }
                    }}
                >
                    {text.confirm}
                </Button>
            </div>
        </div>
    )
}

function CancellationConsequences({
    item,
    locale,
    scope,
}: {
    item: MyRegistrationItem
    locale: Locale
    scope?: 'admin' | 'cabinet'
}) {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationPreview
    const participant = item.participant.name.trim() || item.participant.email
    const { cancel } = item.actions
    const preview = cancel.financialConsequence
    const cutoff = new Date(cancel.cutoffAt)
    const canShowConsequences = cancel.allowed && preview !== null
    const denial = cancel.allowed
        ? null
        : (labels.actions.cancelReasons[cancel.reason ?? 'unavailable'] ??
          labels.actions.cancelReasons.unavailable)
    const freeSeat = preview?.status === 'not_required' && BigInt(item.amountMinor) === 0n
    const noticeTitle = cancellationNoticeTitle(item, preview, locale)
    const variant =
        preview?.status === 'no_refund'
            ? 'danger'
            : preview?.status === 'awaiting_reconciliation'
              ? 'warning'
              : 'info'

    return (
        <div>
            <div className="mb-4 text-muted-foreground">
                <p>
                    {item.event.title} · {participant}
                    {scope === 'admin' ? ` · ${item.registrationId}` : ''}
                </p>
                <p>
                    {text.cutoff}{' '}
                    <time dateTime={cancel.cutoffAt}>
                        {formatDateTime(cutoff, locale, item.event.timezone)}
                    </time>
                    {' · '}
                    {formatTimezoneLabel(item.event.timezone, cutoff, locale)}
                </p>
            </div>
            {denial === null ? null : <p role="status">{denial}</p>}
            {canShowConsequences && preview !== null ? (
                <>
                    {!freeSeat && (
                        <Notice
                            variant={variant}
                            title={noticeTitle}
                            role="region"
                            aria-label={text.forecast}
                        >
                            <p>{text.outcomes[preview.status]}</p>
                            {preview.status !== 'no_refund' && <p className="mt-1">{text.payer}</p>}
                            {scope === 'admin' ? (
                                <p className="mt-1">
                                    {text.share.replace('{amount}', eventPrice(item, locale))}
                                </p>
                            ) : null}
                        </Notice>
                    )}
                    <p
                        className={typographyPresetVariants({
                            preset: 'body',
                            className: 'mt-4 text-muted-foreground',
                        })}
                    >
                        {freeSeat ? text.freeRelease : text.release}
                    </p>
                </>
            ) : null}
            {cancel.allowed && preview === null ? <p role="alert">{text.missing}</p> : null}
        </div>
    )
}

function cancellationNoticeTitle(
    item: MyRegistrationItem,
    preview: CancellationConsequence | null,
    locale: Locale,
) {
    const text = getMessages(locale).cabinet.cancellationPreview
    const amount = cancellationAmount(item, preview, locale)

    if (amount === null) {
        return preview === null ? '' : text.noticeTitles[preview.status]
    }
    return text.amountTitles[
        preview?.status === 'full_refund' ? 'full_refund' : 'no_refund'
    ].replace('{amount}', amount)
}

function cancellationAmount(
    item: MyRegistrationItem,
    preview: CancellationConsequence | null,
    locale: Locale,
) {
    if (
        preview?.status === 'full_refund' &&
        preview.amountMinor !== null &&
        preview.currency !== null
    ) {
        return eventPrice({ amountMinor: preview.amountMinor, currency: preview.currency }, locale)
    }

    if (preview?.status === 'no_refund') {
        const accounted = item.payment?.findLast(
            (payment) => payment.accountedAt !== null && payment.capturedAt !== null,
        )
        return accounted === undefined ? null : eventPrice(accounted, locale)
    }

    return null
}

'use client'

import type { MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Checkbox } from '@repo/core/checkbox'
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogTitle,
    DialogTrigger,
} from '@repo/core/dialog'
import {
    useContext,
    useEffect,
    useEffectEvent,
    useId,
    useLayoutEffect,
    useRef,
    useState,
} from 'react'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { ParticipantSessionContext } from '#/modules/participant-session/session-context'
import { formatDateTime } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { cancellationAnnouncement } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-announcement'
import { CabinetCancellationResult } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation-result'
import { useCabinetCancellation } from '@/[locale]/(private)/cabinet/_components/use-cabinet-cancellation'
import { useCabinetCancellationPreview } from '@/[locale]/(private)/cabinet/_components/use-cabinet-cancellation-preview'

interface CancellationProps {
    allowed?: boolean
    locale: Locale
    registrationId: string
    onAccepted?: () => void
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
    const labels = getMessages(props.locale).cabinet.cancellationPreview
    const resultText = getMessages(props.locale).cabinet.cancellationResult
    const operation = useCabinetCancellation(props.registrationId, props.locale)
    const notifyAccepted = useEffectEvent(() => props.onAccepted?.())
    useEffect(() => {
        if (operation.state.status === 'accepted') {
            notifyAccepted()
        }
    }, [operation.state.status])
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
                <DialogTrigger
                    ref={triggerRef}
                    render={
                        <Button
                            type="button"
                            variant="outline"
                            className="min-w-0 whitespace-normal"
                        />
                    }
                >
                    {started ? resultText.open : labels.open}
                </DialogTrigger>
                <DialogContent
                    showCloseButton={false}
                    className="min-w-0 wrap-anywhere"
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
                    <DialogTitle>{labels.title}</DialogTitle>
                    <DialogDescription>
                        {started ? resultText.description : labels.description}
                    </DialogDescription>
                    <DialogClose
                        ref={closeRef}
                        render={
                            <Button
                                type="button"
                                variant="outline"
                                className="min-w-0 whitespace-normal"
                            />
                        }
                    >
                        {started ? resultText.close : labels.keep}
                    </DialogClose>
                    {!operation.storageAvailable ? (
                        <p role="alert">{resultText.storageUnavailable}</p>
                    ) : null}
                    {props.open ? (
                        started ? (
                            <CabinetCancellationResult
                                operation={operation}
                                locale={props.locale}
                            />
                        ) : (
                            <CancellationPreview
                                {...props}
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
                className={`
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
    locale,
    onConfirm,
    onRetry,
    registrationId,
}: CancellationProps & { onConfirm: () => Promise<void>; onRetry: () => void }) {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationPreview
    const query = useCabinetCancellationPreview(registrationId, locale)

    const pending = query.isPending || query.isFetching
    const failed = query.isError && !pending
    const item = query.isSuccess && !pending ? query.data : null
    const readMessage = failed ? text.failed : labels.unavailable
    const contentMessage = item === null ? readMessage : text.ready
    const announcement = pending ? text.loading : contentMessage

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
                <CancellationConsequences item={item} locale={locale} onConfirm={onConfirm} />
            )}
        </div>
    )
}

function CancellationConsequences({
    item,
    locale,
    onConfirm,
}: {
    item: MyRegistrationItem
    locale: Locale
    onConfirm: () => Promise<void>
}) {
    const labels = getMessages(locale).cabinet
    const text = labels.cancellationPreview
    const { cancel } = item.actions
    const preview = cancel.financialConsequence
    const [acknowledged, setAcknowledged] = useState(false)
    const acknowledgementId = useId()
    const start = new Date(item.event.startsAt)
    const cutoff = new Date(cancel.cutoffAt)
    const canAcknowledge = cancel.allowed && preview !== null
    const denial = cancel.allowed
        ? null
        : (labels.actions.cancelReasons[cancel.reason ?? 'unavailable'] ??
          labels.actions.cancelReasons.unavailable)
    const refundAmount =
        preview?.status === 'full_refund' &&
        preview.amountMinor !== null &&
        preview.currency !== null
            ? eventPrice({ amountMinor: preview.amountMinor, currency: preview.currency }, locale)
            : null

    return (
        <div className="grid gap-4">
            <dl className="grid gap-3">
                <div>
                    <dt className="text-muted-foreground">{labels.place.participant}</dt>
                    <dd>{item.participant.name}</dd>
                    <dd>{item.participant.email}</dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">{labels.eventDetails.title}</dt>
                    <dd>{item.event.title}</dd>
                    <dd>
                        <time dateTime={item.event.startsAt}>
                            {formatDateTime(start, locale, item.event.timezone)}
                        </time>
                        {' · '}
                        {formatTimezoneLabel(item.event.timezone, start, locale)}
                    </dd>
                </div>
                <div>
                    <dt className="text-muted-foreground">{text.cutoff}</dt>
                    <dd>
                        <time dateTime={cancel.cutoffAt}>
                            {formatDateTime(cutoff, locale, item.event.timezone)}
                        </time>
                        {' · '}
                        {formatTimezoneLabel(item.event.timezone, cutoff, locale)}
                    </dd>
                </div>
            </dl>
            {denial === null ? null : <p role="status">{denial}</p>}
            {canAcknowledge && preview !== null ? (
                <>
                    <p>{text.release}</p>
                    <section
                        aria-label={text.forecast}
                        className="grid gap-2 rounded-lg border border-border p-3"
                    >
                        <h3 className="font-medium">{text.forecast}</h3>
                        <p>{text.outcomes[preview.status]}</p>
                        {refundAmount === null ? null : <p>{refundAmount}</p>}
                        <p>{text.payer}</p>
                        <p className="text-muted-foreground">{text.provisional}</p>
                    </section>
                    <label htmlFor={acknowledgementId} className="flex min-h-11 items-center gap-3">
                        <Checkbox className={`
                            size-11
                            after:inset-0
                            focus-visible:outline-3 focus-visible:outline-offset-3
                            focus-visible:outline-ring focus-visible:outline-solid
                        `} id={acknowledgementId} checked={acknowledged} onCheckedChange={setAcknowledged} />
                        <span>{text.acknowledge}</span>
                    </label>
                </>
            ) : null}
            {cancel.allowed && preview === null ? <p role="alert">{text.missing}</p> : null}
            <Button
                type="button"
                variant="destructive"
                className="min-w-0 whitespace-normal"
                disabled={!canAcknowledge || !acknowledged}
                onClick={() => {
                    void onConfirm()
                }}
            >
                {text.confirm}
            </Button>
        </div>
    )
}

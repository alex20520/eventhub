'use client'

import type { Locale } from '#/i18n/messages'
import type { Scope } from '#/modules/management/participant-query'

import { zErrorResponse } from '@repo/api/schemas'
import { Button } from '@repo/core/button'
import { cn } from '@repo/core/cn'
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@repo/core/dialog'
import { Input } from '@repo/core/input'
import { TypographyPreset } from '@repo/core/typography'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { DownloadIcon, InfoIcon, XIcon } from 'lucide-react'
import { useEffect, useId, useRef, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { statuses } from '#/modules/management/participant-query'
import { participantGet } from '#/modules/participant-session/participant-get'
import { useParticipantSession } from '#/modules/participant-session/session-context'

const exportError = zErrorResponse.extend({
    error: zErrorResponse.shape.error
        .pick({ code: true, requestId: true, details: true })
        .partial({ requestId: true, details: true }),
})

async function errorMessage(
    response: Response,
    labels: ReturnType<typeof getMessages>['management'],
) {
    if (response.status === 401) {
        return labels.exportLogin
    }

    if (response.status === 403) {
        return labels.forbidden
    }

    const error = exportError.safeParse(await response.json().catch(() => null)).data?.error

    if (response.status === 429) {
        const seconds = response.headers.get('retry-after') ?? error?.details?.retry_after
        return seconds !== undefined
            ? `${labels.exportRate} ${labels.exportRetry.replace('{seconds}', String(seconds))}`
            : labels.exportRate
    }

    switch (error?.code) {
        case 'export_in_progress': {
            return labels.exportBusy
        }
        case 'export_unavailable': {
            return labels.exportUnavailable
        }
        case 'invalid_management_query': {
            return labels.exportFilter
        }
        default: {
            return [labels.exportFailed, error?.requestId].filter(Boolean).join(' ')
        }
    }
}

export function ManagementExport({
    available = true,
    eventId,
    locale,
    onForbidden,
    scope,
    status,
}: {
    available?: boolean
    eventId: string
    locale: Locale
    scope: Scope
    status: string
    onForbidden: () => void
}) {
    const session = useParticipantSession()
    const labels = getMessages(locale).management
    const active = useRef<AbortController | null>(null)
    const [open, setOpen] = useState(false)
    const id = useId()
    const [exportStatus, setExportStatus] = useState<string | null>(null)
    const pending = exportStatus !== null
    const displayedStatus = exportStatus ?? status
    const filterLabel =
        displayedStatus === 'all'
            ? labels.all
            : statuses
                  .filter((item) => displayedStatus.split(',').includes(item))
                  .map((item) => labels.statuses[item])
                  .join(', ')
    const [message, setMessage] = useState('')
    useEffect(() => () => active.current?.abort(), [])

    async function download() {
        if (active.current) {
            return
        }

        const controller = new AbortController()
        active.current = controller
        setExportStatus(status)
        setMessage('')

        try {
            const query = new URLSearchParams({ scope, status })
            const response = await participantGet(
                session,
                `/api/participant/management-events/${encodeURIComponent(eventId)}/participants/export?${query}`,
                { signal: controller.signal },
            )

            if (!response || controller.signal.aborted) {
                return
            }

            if (!response.ok) {
                const reason = await errorMessage(response, labels)

                if (controller.signal.aborted) {
                    return
                }

                if (response.status === 403) {
                    onForbidden()
                }

                setMessage(reason)
                return
            }

            const filename = /^attachment; filename="(participants-[0-9a-f-]{36}\.csv)"$/i.exec(
                response.headers.get('content-disposition') ?? '',
            )?.[1]

            if (
                filename === undefined ||
                response.headers.get('content-type')?.split(';')[0] !== 'text/csv'
            ) {
                throw new Error('invalid_csv')
            }

            const expectedBytes = response.headers.get('x-export-bytes')
            const blob = await response.blob()

            if (expectedBytes !== String(blob.size) || blob.size === 0) {
                throw new Error('incomplete_csv')
            }

            if (controller.signal.aborted) {
                return
            }

            // Во время чтения тела cookie могла смениться без доступного storage-уведомления.
            const verified = await session.runProtected(session.ownerUserId, async () => response, {
                waitForIdle: true,
            })

            if (verified === null || controller.signal.aborted) {
                return
            }

            const url = URL.createObjectURL(blob)

            try {
                const link = document.createElement('a')
                link.href = url
                link.download = filename
                link.click()
                setMessage(labels.exportDone)
            } finally {
                setTimeout(() => URL.revokeObjectURL(url), 0)
            }
        } catch {
            if (!controller.signal.aborted) {
                setMessage(labels.exportFailed)
            }
        } finally {
            if (!controller.signal.aborted) {
                setExportStatus(null)
            }

            active.current = null
        }
    }

    if (!available && !pending) {
        return null
    }

    return (
        <section className={cn(typographyPresetVariants({ preset: 'body' }), 'grid gap-2')}>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogTrigger render={<Button type="button" className={`
                            w-full
                            sm:w-auto sm:justify-self-start
                        `} />}>
                    <DownloadIcon aria-hidden="true" />
                    {labels.exportOpen}
                </DialogTrigger>
                <DialogContent className="max-w-[680px] wrap-anywhere" showCloseButton={false}>
                    <DialogHeader>
                        <DialogTitle>{labels.exportTitle}</DialogTitle>
                    </DialogHeader>
                    <DialogClose
                        render={
                            <Button
                                variant="ghost"
                                size="icon"
                                className="absolute top-3 right-3 min-h-11 min-w-11"
                            />
                        }
                        aria-label={labels.exportClose}
                    >
                        <XIcon aria-hidden="true" />
                    </DialogClose>
                    <DialogDescription>
                        {labels.exportHint} {labels.exportSnapshot}
                    </DialogDescription>
                    <div className={`
                        grid min-w-0 gap-4
                        sm:grid-cols-2
                    `}>
                        <div
                            className="grid min-w-0 gap-2"
                            role="group"
                            aria-labelledby={`${id}-status`}
                        >
                            <TypographyPreset as="p" id={`${id}-status`} preset="label">
                                {labels.statusLabel}
                            </TypographyPreset>
                            <p className={`
                                flex min-h-12 items-center rounded-md border bg-muted px-3 py-2
                                wrap-anywhere
                            `}>{filterLabel}</p>
                        </div>
                        <div className="grid min-w-0 gap-2">
                            <TypographyPreset as="label" htmlFor={`${id}-format`} preset="label">
                                {labels.exportFormat}
                            </TypographyPreset>
                            <Input id={`${id}-format`} value={labels.exportEncoding} disabled />
                        </div>
                    </div>
                    <div className="grid min-w-0 gap-2">
                        <TypographyPreset as="p" preset="label">
                            {labels.exportSchema}
                        </TypographyPreset>
                        <pre
                            className={cn(typographyPresetVariants({ preset: 'technical-value' }), `
                            rounded-md border bg-muted p-4
                            whitespace-pre-wrap
                        `)}
                            aria-label={labels.exportSchema}
                        >
                            e-mail;имя;дата записи;статус записи
                        </pre>
                        <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                            {labels.exportDates}
                        </TypographyPreset>
                    </div>
                    <div className={`
                        flex items-start gap-3 rounded-sm border border-info/30 bg-info-soft p-4
                        text-info
                    `}>
                        <InfoIcon aria-hidden="true" className="size-5 shrink-0" />
                        <p>{labels.exportNotice}</p>
                    </div>
                    {open && (
                        <p role="status" aria-atomic="true" className="wrap-anywhere">
                            {pending ? [labels.exportPending, filterLabel].join(' ') : message}
                        </p>
                    )}
                    <DialogFooter>
                        <DialogClose render={<Button type="button" variant="outline" />}>
                            {labels.exportClose}
                        </DialogClose>
                        <Button
                            type="button"
                            loading={pending}
                            onClick={() => {
                                void download()
                            }}
                        >
                            <DownloadIcon aria-hidden="true" />
                            {labels.exportCsv}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {!open && (
                <p role="status" aria-atomic="true" className="wrap-anywhere text-muted-foreground">
                    {pending ? [labels.exportPending, filterLabel].join(' ') : message}
                </p>
            )}
        </section>
    )
}

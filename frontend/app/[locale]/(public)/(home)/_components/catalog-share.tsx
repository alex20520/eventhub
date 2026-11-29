'use client'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { Tooltip, TooltipContent, TooltipTrigger } from '@repo/core/tooltip'
import { CheckIcon, Share2Icon } from 'lucide-react'
import { useEffect, useId, useRef, useState } from 'react'

import { getMessages } from '#/i18n/messages'
import { copyText } from '#/utils/clipboard'

export function CatalogShare({ disabled, locale }: { disabled: boolean; locale: Locale }) {
    const labels = getMessages(locale).catalog
    const [status, setStatus] = useState<'copied' | 'error'>('copied')
    const [noticeOpen, setNoticeOpen] = useState(false)
    const [sharing, setSharing] = useState(false)
    const triggerId = useId()
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null)

    function clearNoticeTimer() {
        if (timer.current === null) {
            return
        }

        clearTimeout(timer.current)
        timer.current = null
    }

    useEffect(() => clearNoticeTimer, [])

    function showNotice(next: 'copied' | 'error') {
        clearNoticeTimer()
        setStatus(next)
        setNoticeOpen(true)
        timer.current = setTimeout(() => setNoticeOpen(false), 2000)
    }

    async function copyLink() {
        if (sharing) {
            return
        }

        clearNoticeTimer()
        setNoticeOpen(false)
        setSharing(true)

        try {
            await copyText(globalThis.location.href)
            showNotice('copied')
        } catch {
            showNotice('error')
        } finally {
            setSharing(false)
        }
    }

    return (
        <Tooltip
            open={noticeOpen}
            triggerId={triggerId}
            onOpenChange={(open, details) => {
                if (open || details.reason !== 'escape-key') {
                    return
                }

                clearNoticeTimer()
                setNoticeOpen(false)
            }}
        >
            <TooltipTrigger
                id={triggerId}
                render={
                    <Button
                        aria-label={labels.shareSelection}
                        aria-busy={sharing}
                        aria-disabled={disabled || sharing}
                        className="px-3 text-xs"
                        disabled={disabled}
                        size="sm"
                        type="button"
                        variant="ghost"
                    />
                }
                onClick={() => {
                    void copyLink()
                }}
            >
                {noticeOpen && status === 'copied' ? (
                    <CheckIcon aria-hidden="true" className="size-4.5" />
                ) : (
                    <Share2Icon aria-hidden="true" className="size-4.5" />
                )}
                {labels.shareSelection}
            </TooltipTrigger>
            <TooltipContent
                side="top"
                sideOffset={12}
                align="end"
                className="max-w-[min(20rem,calc(100vw-2rem))]"
            >
                <span role="status">
                    {status === 'copied' ? labels.linkCopied : labels.shareError}
                </span>
            </TooltipContent>
        </Tooltip>
    )
}

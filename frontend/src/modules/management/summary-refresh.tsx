'use client'

import type { Locale } from '#/i18n/messages'

import { Button } from '@repo/core/button'
import { TypographyPreset } from '@repo/core/typography'
import { RefreshCwIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'

export function SummaryRefresh({
    locale,
    onRefresh,
    pending = false,
}: {
    locale: Locale
    pending?: boolean
    onRefresh: () => void
}) {
    const labels = getMessages(locale).management
    return (
        <div className={`
            grid w-full shrink-0 gap-2
            sm:w-auto
        `}>
            <Button
                type="button"
                variant="outline"
                loading={pending}
                focusableWhenDisabled
                onClick={onRefresh}
            >
                <RefreshCwIcon aria-hidden="true" />
                {labels.retry}
            </Button>
            {pending && (
                <TypographyPreset as="p" preset="body" role="status">
                    {labels.summaryRefreshing}
                </TypographyPreset>
            )}
        </div>
    )
}

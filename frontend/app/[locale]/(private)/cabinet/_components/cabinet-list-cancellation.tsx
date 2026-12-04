'use client'

import type { Locale } from '#/i18n/messages'

import { getMessages } from '#/i18n/messages'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'

export function CabinetListCancellation({
    allowed,
    locale,
    onAccepted,
    participantName,
    participantRow = false,
    registrationId,
}: {
    allowed: boolean
    locale: Locale
    participantName: string
    participantRow?: boolean
    registrationId: string
    onAccepted?: () => void
}) {
    return (
        <div className="grid min-w-0">
            <CabinetCancellation
                registrationId={registrationId}
                locale={locale}
                allowed={allowed}
                triggerProps={{
                    'aria-label': getMessages(locale).cabinet.list.cancelParticipant.replace(
                        '{name}',
                        participantName,
                    ),
                    variant: participantRow ? 'destructive-ghost' : 'ghost',
                    size: 'sm',
                    className: 'min-w-0 whitespace-normal text-xs',
                }}
                onAccepted={onAccepted}
            />
        </div>
    )
}

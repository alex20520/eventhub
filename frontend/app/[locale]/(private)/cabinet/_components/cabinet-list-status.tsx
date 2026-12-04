import type { MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Badge } from '@repo/core/badge'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import { financialStatusLabel, seatStates } from '#/modules/registration/registration-status'

const financialTones = {
    not_required: 'outline',
    awaiting_reconciliation: 'warning',
    no_refund: 'outline',
    refund_pending: 'info',
    refunded: 'success',
    refund_failed: 'destructive',
} as const

export function CabinetListStatus({ item, locale }: { item: MyRegistrationItem; locale: Locale }) {
    const labels = getMessages(locale)
    const state = seatStates[item.status]
    const financialState = item.financial?.status

    return (
        <>
            <PlaceStatus state={state} locale={locale} />
            {financialState !== undefined && (
                <Badge variant={financialTones[financialState]} className="text-left">
                    <span className="sr-only">{labels.cabinet.cancellationResult.financial}: </span>
                    {financialStatusLabel(financialState, labels)}
                </Badge>
            )}
        </>
    )
}

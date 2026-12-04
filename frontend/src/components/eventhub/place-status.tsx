import type { Locale } from '#/i18n/messages'
import type { RegistrationState } from '#/modules/registration/registration-status'

import { Badge } from '@repo/core/badge'
import { cn } from '@repo/core/cn'
import { CheckIcon, ClockIcon, XIcon } from 'lucide-react'

import { getMessages } from '#/i18n/messages'
import { registrationLabel, registrationTones } from '#/modules/registration/registration-status'

const placeIcons = {
    confirmed: CheckIcon,
    free: CheckIcon,
    cancelled: XIcon,
    expired: ClockIcon,
    pendingPayment: ClockIcon,
}

export function PlaceStatus({
    className,
    locale,
    state,
}: {
    className?: string
    locale: Locale
    state: RegistrationState
}) {
    const labels = getMessages(locale).status
    const StatusIcon = placeIcons[state]

    return (
        <Badge
            variant={registrationTones[state]}
            className={cn('justify-self-start text-left', className)}
            data-place-status={state}
        >
            <StatusIcon aria-hidden="true" className="shrink-0" />
            <span className="sr-only">{labels.place}: </span>
            <span>{registrationLabel(state, labels.states)}</span>
        </Badge>
    )
}

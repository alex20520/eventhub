import type { MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { RegistrationState } from '#/modules/registration/registration-status'

import { Badge } from '@repo/core/badge'
import { buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { cn } from '@repo/core/cn'
import { CheckIcon, ClockIcon, XIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { registrationLabel, registrationTones } from '#/modules/registration/registration-status'
import { formatDateTime, getCalendarDateParts } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { CabinetGroupLink } from '@/[locale]/(private)/cabinet/_components/cabinet-group-link'
import { CabinetReschedule } from '@/[locale]/(private)/cabinet/_components/cabinet-reschedule'

const seatStates: Record<MyRegistrationItem['status'], RegistrationState> = {
    pending_payment: 'pendingPayment',
    confirmed: 'confirmed',
    expired: 'expired',
    cancelled: 'cancelled',
}

export function CabinetListCard({ item, locale }: { item: MyRegistrationItem; locale: Locale }) {
    const labels = getMessages(locale)
    const start = new Date(item.event.startsAt)
    const date = getCalendarDateParts(start, locale, item.event.timezone)
    const state = seatStates[item.status]
    const StatusIcon = {
        confirmed: CheckIcon,
        cancelled: XIcon,
        expired: ClockIcon,
        pending_payment: ClockIcon,
    }[item.status]
    const href = localizedPath(
        `/cabinet/registrations/${encodeURIComponent(item.registrationId)}`,
        locale,
    )

    return (
        <Card className={`
            grid grid-cols-[4.5rem_minmax(0,1fr)] gap-0 py-0
            sm:grid-cols-[6.75rem_minmax(0,1fr)]
        `}>
            <div aria-hidden="true" className={`
                flex flex-col items-center justify-center gap-2 border-r border-dashed border-input
                bg-(--canvas-deep) px-1 py-6 text-center
            `}>
                <span className={`
                    font-display text-[32px] leading-none
                    sm:text-[40px]
                `}>{date.day}</span>
                <span className={`
                    text-[10px] font-extrabold tracking-wide text-muted-foreground uppercase
                `}>
                    {date.month}
                    <br />
                    {date.year}
                </span>
            </div>
            <div className={`
                grid min-w-0 gap-5 p-4
                sm:p-6
                lg:grid-cols-[minmax(0,1fr)_auto] lg:items-center lg:gap-8
            `}>
                <div className="grid min-w-0 gap-2.5 wrap-anywhere">
                    <Badge
                        variant={registrationTones[state]}
                        className="justify-self-start text-left"
                    >
                        <StatusIcon aria-hidden="true" className="shrink-0" />
                        {registrationLabel(state, labels.status.states)}
                    </Badge>
                    <h2 aria-label={item.event.title} className={`
                        font-display text-[20px]/snug tracking-tight
                        sm:text-xl/snug
                    `}>
                        <Link
                            href={href}
                            prefetch={false}
                            aria-label={`${labels.cabinet.viewDetails}: ${item.event.title}, ${item.participant.name}`}
                            className={`
                                inline-flex min-h-11 items-center
                                hover:underline
                            `}
                        >
                            {item.event.title}
                        </Link>
                    </h2>
                    <p className="text-sm/relaxed text-muted-foreground">
                        <time dateTime={item.event.startsAt}>
                            {formatDateTime(start, locale, item.event.timezone)}
                        </time>
                        {' · '}
                        {formatTimezoneLabel(item.event.timezone, start, locale)}
                    </p>
                    <p className="text-sm/relaxed text-muted-foreground">
                        <span>{item.participant.name}</span>
                        {' · '}
                        <span>{item.participant.email}</span>
                    </p>
                    {item.isGroupAuthor ? (
                        <CabinetGroupLink groupId={item.groupId} locale={locale} />
                    ) : null}
                    <CabinetReschedule event={item.event} locale={locale} />
                </div>
                {item.event.published && (
                    <Link
                        href={localizedPath(`/events/${encodeURIComponent(item.eventId)}`, locale)}
                        prefetch={false}
                        aria-label={`${labels.cabinet.openEvent}: ${item.event.title}, ${item.participant.name}`}
                        className={cn(
                            buttonVariants({
                                variant: 'outline',
                                className: 'min-w-0 w-full whitespace-normal text-center lg:w-auto',
                            }),
                        )}
                    >
                        {labels.cabinet.openEvent}
                    </Link>
                )}
            </div>
        </Card>
    )
}

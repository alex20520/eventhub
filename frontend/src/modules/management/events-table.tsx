import type { ManagementEvent } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Badge } from '@repo/core/badge'
import { buttonVariants } from '@repo/core/button'
import { cn } from '@repo/core/cn'
import { ChevronRightIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { ManagementCapacityWarning } from '#/modules/management/capacity-warning'
import { OccupancySummaryLink } from '#/modules/management/occupancy-summary-link'

const cell =
    'flex min-w-0 items-start justify-between gap-4 py-1.5 text-right lg:table-cell lg:p-4 lg:text-left lg:align-middle'
const mobileLabel =
    'shrink-0 text-2xs font-extrabold tracking-wide text-(--ink-tertiary) uppercase lg:hidden'

function RegistrationStatus({ event, locale }: { event: ManagementEvent; locale: Locale }) {
    const labels = getMessages(locale).management
    const { canRegister, reason } = event.availability
    const conflict = reason === 'capacity_conflict'
    const full = reason === 'no_seats'
    const open = event.published && canRegister
    const closedVariant = conflict || full ? 'warning' : 'outline'
    const variant = open ? 'success' : closedVariant
    const closedLabels = {
        capacity_conflict: labels.capacityConflictStatus,
        no_seats: labels.noSeats,
        registration_not_open: labels.registrationNotOpen,
        registration_closed: labels.registrationClosed,
    }
    let text: string = labels.registrationClosed

    if (open) {
        text = labels.registrationOpen
    } else if (event.published && reason !== null) {
        text = closedLabels[reason]
    }

    return <Badge variant={variant}>{text}</Badge>
}

export function EventsTable({
    bitrixAdminUrl,
    items,
    locale,
    scope,
}: {
    bitrixAdminUrl?: string
    items: ManagementEvent[]
    locale: Locale
    scope: 'admin' | 'organizer'
}) {
    const labels = getMessages(locale).management
    const number = new Intl.NumberFormat(locale)

    return (
        <table aria-label={labels[scope]} className={`
            block w-full text-sm
            lg:table lg:table-fixed
        `}>
            <thead className={`
                hidden bg-muted text-left text-2xs font-extrabold tracking-wide
                text-muted-foreground uppercase
                lg:table-header-group
            `}>
                <tr className={`
                    border-b border-input
                    [&>th]:px-4 [&>th]:py-3
                `}>
                    <th scope="col" className="w-[29%]">
                        {labels.events}
                    </th>
                    <th scope="col" className="w-[23%]">
                        {labels.eventDate}
                    </th>
                    <th scope="col" className="w-[17%]">
                        {labels.occupied}
                    </th>
                    <th scope="col" className="w-[20%]">
                        {labels.registration}
                    </th>
                    <th scope="col">
                        <span className="sr-only">{labels.participants}</span>
                    </th>
                </tr>
            </thead>
            <tbody className={`
                block
                lg:table-row-group
            `}>
                {items.map((event) => (
                    <EventRow
                        key={event.eventId}
                        {...{ event, bitrixAdminUrl, locale, scope, number }}
                    />
                ))}
            </tbody>
        </table>
    )
}

function EventRow({
    bitrixAdminUrl,
    event,
    locale,
    number,
    scope,
}: {
    bitrixAdminUrl?: string
    event: ManagementEvent
    locale: Locale
    number: Intl.NumberFormat
    scope: 'admin' | 'organizer'
}) {
    const labels = getMessages(locale).management
    const href = localizedPath(
        `/${scope}/events/${encodeURIComponent(event.eventId)}/participants`,
        locale,
    )
    const actionLabel = `${labels.participants}: ${event.title}`
    const date = new Intl.DateTimeFormat(locale, {
        dateStyle: 'long',
        timeStyle: 'short',
        timeZone: event.timezone,
    }).format(new Date(event.startsAt))

    return (
        <>
            <tr className={`
                block border-b px-4 py-3
                last:border-b-0
                hover:bg-muted/40
                lg:table-row lg:p-0
            `}>
                <td className={`
                    block min-w-0 pb-3
                    lg:table-cell lg:p-4 lg:align-middle
                `}>
                    <h2 className="font-bold wrap-anywhere">
                        <Link
                            prefetch={false}
                            href={href}
                            className="hover:text-primary hover:underline"
                        >
                            {event.title}
                        </Link>
                    </h2>
                    <p className="mt-1 text-xs wrap-anywhere text-muted-foreground">
                        <span className="sr-only">{labels.eventId}: </span>
                        {event.eventId}
                    </p>
                    {!event.published && (
                        <Badge className="mt-2" variant="outline">
                            {labels.unpublished}
                        </Badge>
                    )}
                    <OccupancySummaryLink {...{ event, locale }} className="mt-2" />
                </td>
                <td className={cell}>
                    <span className={mobileLabel}>{labels.eventDate}</span>
                    <div className="min-w-0 text-xs wrap-anywhere">
                        <time dateTime={event.startsAt}>{date}</time>
                        <p className="mt-1 text-(--ink-tertiary)">{event.timezone}</p>
                    </div>
                </td>
                <td className={cell}>
                    <span className={mobileLabel}>{labels.occupied}</span>
                    <div className="min-w-0 wrap-anywhere">
                        <p className="font-mono tabular-nums">
                            {number.format(event.occupiedSeats)} / {number.format(event.capacity)}
                        </p>
                        <p className="mt-1 text-xs text-muted-foreground">
                            {labels.available}: {number.format(event.availability.availableSeats)}
                        </p>
                    </div>
                </td>
                <td className={cell}>
                    <span className={mobileLabel}>{labels.registration}</span>
                    <RegistrationStatus {...{ event, locale }} />
                </td>
                <td className={cn(cell, `
                    pt-3
                    lg:text-right
                `)}>
                    <Link
                        prefetch={false}
                        href={href}
                        aria-label={actionLabel}
                        className={buttonVariants({
                            variant: 'ghost',
                            size: 'default',
                            className: 'w-full lg:w-auto',
                        })}
                    >
                        <span className="lg:sr-only">{labels.participants}</span>
                        <ChevronRightIcon aria-hidden="true" />
                    </Link>
                </td>
            </tr>
            {event.warning && (
                <tr className={`
                    block border-b
                    last:border-b-0
                    lg:table-row
                `}>
                    <td colSpan={5} className={`
                        block p-4
                        lg:table-cell
                    `}>
                        <div className={`
                            rounded-sm border border-warning/30 bg-warning-soft p-4 text-sm
                            text-warning
                        `}>
                            <ManagementCapacityWarning {...{ event, locale, bitrixAdminUrl }} />
                        </div>
                    </td>
                </tr>
            )}
        </>
    )
}

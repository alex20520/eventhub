import type { MyRegistrationItem } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Badge } from '@repo/core/badge'
import { buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { cn } from '@repo/core/cn'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'
import { formatDateTime, getCalendarDateParts } from '#/utils/date'
import { formatTimezoneLabel } from '#/utils/timezone'
import { CabinetGroupLink } from '@/[locale]/(private)/cabinet/_components/cabinet-group-link'
import { CabinetListCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-list-cancellation'
import { CabinetListStatus } from '@/[locale]/(private)/cabinet/_components/cabinet-list-status'

const outlineActionClassName = cn(
    buttonVariants({
        variant: 'outline',
        size: 'sm',
        className: 'min-w-0 w-full whitespace-normal text-center text-xs',
    }),
)

export function CabinetListCard({
    item,
    locale,
    members,
    onAccepted,
    ownerEmail,
}: {
    item: MyRegistrationItem
    locale: Locale
    members?: MyRegistrationItem[]
    ownerEmail?: string
    onAccepted?: () => void
}) {
    const labels = getMessages(locale)
    const bookedForColleague =
        item.isGroupAuthor &&
        ownerEmail !== undefined &&
        ownerEmail !== '' &&
        item.participant.email.toLowerCase() !== ownerEmail.toLowerCase()
    const representative = members?.find(
        (seat) => seat.participant.email.toLowerCase() === ownerEmail?.toLowerCase(),
    )
    const colleagues = members?.filter((seat) => seat !== representative)
    const representativeName = representative?.participant.name || representative?.participant.email
    const personalSeat = members ? representative : item
    const start = new Date(item.event.startsAt)
    const date = getCalendarDateParts(start, locale, item.event.timezone)
    const pay =
        item.isGroupAuthor && item.actions.pay?.allowed && item.actions.pay.groupId === item.groupId
            ? item.actions.pay
            : null

    return (
        <Card className={`
            grid grid-cols-1 gap-0 overflow-hidden py-0
            md:grid-cols-[110px_minmax(0,1fr)_auto]
        `}>
            <div aria-hidden="true" className={`
                flex items-center gap-2 border-b border-dashed border-input bg-(--canvas-deep) px-4
                py-2
                md:row-span-2 md:flex-col md:justify-center md:border-r md:border-b-0 md:px-1
                md:py-6 md:text-center
            `}>
                <span className={`
                    font-display text-2xl leading-none
                    md:text-3xl
                `}>{date.day}</span>
                <span className={`
                    text-xs font-extrabold tracking-wide text-muted-foreground uppercase
                `}>
                    {date.month}{' '}
                    <br className={`
                        hidden
                        md:block
                    `} />
                    {date.year}
                </span>
            </div>
            <div className={`
                grid min-w-0 content-start gap-5 p-4
                sm:p-6
            `}>
                <div className="grid min-w-0 gap-2.5 wrap-anywhere">
                    <div className="flex flex-wrap items-center gap-2">
                        <CabinetListStatus item={item} locale={locale} />
                        {members && (
                            <Badge variant="outline">
                                {labels.cabinet.list.groupRepresentative}
                            </Badge>
                        )}
                    </div>
                    <h2 aria-label={item.event.title} className={`
                        font-display text-xl/snug tracking-tight
                        sm:text-xl/snug
                    `}>
                        {item.event.title}
                    </h2>
                    <p className="text-sm/relaxed text-muted-foreground">
                        <time dateTime={item.event.startsAt}>
                            {formatDateTime(start, locale, item.event.timezone)}
                        </time>
                        {' · '}
                        {formatTimezoneLabel(item.event.timezone, start, locale)}
                    </p>
                    {colleagues ? (
                        <>
                            <p className="text-sm text-muted-foreground">
                                {representative && colleagues.length === 0
                                    ? representativeName
                                    : representative
                                      ? labels.cabinet.list.moreParticipants[
                                            new Intl.PluralRules(locale).select(
                                                colleagues.length,
                                            ) === 'one'
                                                ? 'one'
                                                : 'other'
                                        ]
                                            .replace('{name}', representativeName ?? '')
                                            .replace('{count}', String(colleagues.length))
                                      : `${labels.cabinet.groupDetails.participants} · ${colleagues.length}`}
                            </p>
                            <ul className="grid gap-2">
                                {colleagues.map((seat) => (
                                    <li key={seat.registrationId} className={`
                                        flex flex-wrap items-center gap-2 rounded-sm
                                        bg-(--canvas-deep) p-3 text-xs
                                    `}>
                                        <strong className="me-auto">{seat.participant.name}</strong>
                                        <span className="text-muted-foreground">
                                            {seat.participant.email}
                                        </span>
                                        <CabinetListStatus item={seat} locale={locale} />
                                        {seat.actions.cancel.allowed && (
                                            <div className="flex w-full justify-end">
                                                <CabinetListCancellation
                                                    registrationId={seat.registrationId}
                                                    participantName={
                                                        seat.participant.name ||
                                                        seat.participant.email
                                                    }
                                                    locale={locale}
                                                    allowed
                                                    participantRow
                                                    onAccepted={onAccepted}
                                                />
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </>
                    ) : (
                        <p className="text-sm/relaxed text-muted-foreground">
                            {bookedForColleague && (
                                <Badge variant="outline" className="me-2">
                                    {labels.cabinet.list.colleague}
                                </Badge>
                            )}
                            {item.participant.name} · {item.participant.email}
                        </p>
                    )}
                </div>
            </div>
            <div className={`
                grid min-w-0 content-center gap-2 px-4 pb-4
                md:col-start-3 md:row-start-1 md:w-[214px] md:content-start md:p-6
            `}>
                {item.event.published && (
                    <Link
                        href={localizedPath(`/events/${encodeURIComponent(item.eventId)}`, locale)}
                        prefetch={false}
                        aria-label={`${labels.cabinet.openEvent}: ${item.event.title}, ${item.participant.name}`}
                        className={outlineActionClassName}
                    >
                        {labels.cabinet.openEvent}
                    </Link>
                )}
                <CabinetGroupLink
                    groupId={item.groupId}
                    locale={locale}
                    label={
                        item.isGroupAuthor
                            ? labels.cabinet.paymentsAndRefunds
                            : labels.cabinet.registration
                    }
                    className={outlineActionClassName}
                />
                {pay ? (
                    <Link
                        href={localizedPath(
                            `/event-registrations/${encodeURIComponent(pay.groupId)}/checkout`,
                            locale,
                        )}
                        prefetch={false}
                        aria-label={`${labels.checkout.pay} · ${eventPrice(pay, locale)}`}
                        className={buttonVariants({
                            variant: 'default',
                            size: 'sm',
                            className: 'w-full min-w-0 whitespace-normal text-xs',
                        })}
                    >
                        {labels.cabinet.list.pay} · {eventPrice(pay, locale)}
                    </Link>
                ) : null}
                {personalSeat && (
                    <CabinetListCancellation
                        registrationId={personalSeat.registrationId}
                        participantName={
                            personalSeat.participant.name || personalSeat.participant.email
                        }
                        locale={locale}
                        allowed={personalSeat.actions.cancel.allowed}
                        onAccepted={onAccepted}
                    />
                )}
            </div>
            <div className={`
                col-span-full min-w-0 p-4 text-xs/relaxed wrap-anywhere text-muted-foreground
                md:col-span-2 md:col-start-2 md:pl-6
            `}>
                <CabinetListConditions item={item} locale={locale} />
            </div>
        </Card>
    )
}

function CabinetListConditions({ item, locale }: { item: MyRegistrationItem; locale: Locale }) {
    const labels = getMessages(locale).cabinet

    const format = (value: string) => {
        const date = new Date(value)
        return `${formatDateTime(date, locale, item.event.timezone)} ${formatTimezoneLabel(item.event.timezone, date, locale)}`
    }

    if (item.status === 'pending_payment' && item.holdExpiresAt !== null) {
        return (
            <p>
                {labels.list.holdUntil.replace('{time}', format(item.holdExpiresAt))}
                {!item.isGroupAuthor ? ` ${labels.actions.payerOnly}` : ''}
            </p>
        )
    }

    const cancellation = item.actions.cancel.allowed
        ? labels.list.cancelUntil.replace('{time}', format(item.actions.cancel.cutoffAt))
        : labels.actions.cancelReasons[item.actions.cancel.reason ?? 'unavailable']
    return (
        <p>
            {labels.list.price.replace('{price}', eventPrice(item, locale))} · {cancellation}
        </p>
    )
}

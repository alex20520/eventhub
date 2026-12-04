import type { ManagementParticipants } from '@repo/api'

import type { Locale } from '#/i18n/messages'
import type { Scope } from '#/modules/management/participant-query'

import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { registrationCardHref } from '#/modules/management/participant-query'

export function ManagementParticipantTable({
    data,
    locale,
    page,
    scope,
    status,
}: {
    data: ManagementParticipants
    locale: Locale
    page: number
    scope: Scope
    status: string
}) {
    const { cabinet, management: labels } = getMessages(locale)
    const time = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: data.event.timezone,
    })
    const columns = [
        labels.participant,
        labels.seatGroup,
        labels.registeredAt,
        labels.price,
        labels.statusLabel,
        labels.payment,
        labels.refund,
    ]
    return (
        <table className={`
            block w-full min-w-0
            xl:table xl:table-fixed
        `}>
            <thead className={`
                sr-only
                xl:not-sr-only xl:table-header-group
            `}>
                <tr>
                    {columns.map((label) => (
                        <th key={label} scope="col" className="p-2 text-start">
                            {label}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody className={`
                grid gap-3
                xl:table-row-group
            `}>
                {data.items.map((seat) => {
                    const values = [
                        <>
                            {seat.participantName}
                            <br />
                            {seat.participantEmail}
                        </>,
                        <>
                            {scope === 'admin' ? (
                                <Link
                                    className="inline-flex min-h-11 items-center underline"
                                    prefetch={false}
                                    href={registrationCardHref(
                                        locale,
                                        seat.registrationId,
                                        page,
                                        status,
                                    )}
                                >
                                    {seat.registrationId}
                                </Link>
                            ) : (
                                seat.registrationId
                            )}
                            <br />
                            {seat.groupId}
                        </>,
                        <>
                            <time dateTime={seat.createdAt}>
                                {time.format(new Date(seat.createdAt))}
                            </time>{' '}
                            · {data.event.timezone}
                        </>,
                        eventPrice(seat, locale),
                        labels.statuses[seat.status],
                        seat.payment.length > 0
                            ? seat.payment.map((p) => (
                                  <div key={p.paymentId}>{labels.paymentStates[p.status]}</div>
                              ))
                            : labels.noOperations,
                        <>
                            {seat.refund.map((r) => (
                                <div key={r.refundId}>
                                    {cabinet.cancellationResult.refundStatuses[r.status]}
                                </div>
                            ))}
                            {seat.financial
                                ? cabinet.cancellationResult.outcomes[seat.financial.status]
                                : seat.refund.length === 0 && labels.noOperations}
                        </>,
                    ]
                    return (
                        <tr key={seat.registrationId} className={`
                                grid min-w-0 border-t align-top
                                sm:grid-cols-2
                                xl:table-row
                            `}>
                            {columns.map((label, index) => (
                                <td key={label} className="min-w-0 p-2 wrap-anywhere">
                                    <span aria-hidden="true" className={`
                                            block font-semibold
                                            xl:hidden
                                        `}>
                                        {label}
                                    </span>
                                    {values[index]}
                                </td>
                            ))}
                        </tr>
                    )
                })}
            </tbody>
        </table>
    )
}

import type { MyRegistrationGroupSeat } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@repo/core/table'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { seatStates } from '#/modules/registration/registration-status'

import { CabinetListCancellation } from './cabinet-list-cancellation'
import { SeatReservationDetails } from './cabinet-place'

export function ParticipantsTable({
    seats,
    timezone,
    locale,
    onAccepted,
}: {
    seats: MyRegistrationGroupSeat[]
    timezone: string
    locale: Locale
    onAccepted?: () => void
}) {
    const labels = getMessages(locale).cabinet

    return (
        <div className="overflow-hidden rounded-lg border border-border bg-card">
            <Table aria-label={labels.groupDetails.participants}>
                <TableHeader className="max-md:sr-only">
                    <TableRow>
                        <TableHead>{labels.place.participant}</TableHead>
                        <TableHead>{labels.groupDetails.seatPrice}</TableHead>
                        <TableHead>{labels.groupDetails.seatStatus}</TableHead>
                        <TableHead>
                            <span className="sr-only">{labels.actions.title}</span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                {seats.map((seat) => {
                    const { name, email } = seat.participant
                    const hasDetails =
                        seat.cancellation != null ||
                        (seat.status === 'pending_payment' && seat.holdExpiresAt !== null)
                    return (
                        <TableBody
                            key={seat.registrationId}
                            aria-label={name || email}
                            className="border-b border-border last:border-0 max-md:block"
                        >
                            <TableRow className="border-0 max-md:grid max-md:gap-2 max-md:p-4 max-md:[&>td]:p-0">
                                <TableCell>
                                    <strong>{name}</strong>
                                    <div className="text-xs text-muted-foreground">{email}</div>
                                </TableCell>
                                <TableCell>
                                    <span className="md:hidden">
                                        {labels.groupDetails.seatPrice} ·{' '}
                                    </span>
                                    {eventPrice(seat, locale)}
                                </TableCell>
                                <TableCell>
                                    <PlaceStatus state={seatStates[seat.status]} locale={locale} />
                                </TableCell>
                                <TableCell className="justify-items-start md:justify-items-end">
                                    {seat.actions.cancel.allowed && (
                                        <CabinetListCancellation
                                            participantRow
                                            allowed
                                            locale={locale}
                                            participantName={name || email}
                                            registrationId={seat.registrationId}
                                            onAccepted={onAccepted}
                                        />
                                    )}
                                </TableCell>
                            </TableRow>
                            {hasDetails && (
                                <TableRow className="border-0 max-md:block">
                                    <TableCell colSpan={4} className="space-y-2 pt-0 max-md:block">
                                        <SeatReservationDetails
                                            item={seat}
                                            locale={locale}
                                            timezone={timezone}
                                        />
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    )
                })}
            </Table>
        </div>
    )
}

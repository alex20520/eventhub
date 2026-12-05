import type { MyRegistrationGroupSeat } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@repo/core/table'
import { TypographyPreset } from '@repo/core/typography'

import { PlaceStatus } from '#/components/eventhub/place-status'
import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { seatStates } from '#/modules/registration/registration-status'

import { CabinetListCancellation } from './cabinet-list-cancellation'
import { SeatReservationDetails } from './cabinet-place'

export function ParticipantsTable({
    locale,
    onAccepted,
    seats,
    timezone,
}: {
    locale: Locale
    seats: MyRegistrationGroupSeat[]
    timezone: string
    onAccepted?: () => void
}) {
    const labels = getMessages(locale).cabinet

    return (
        <div className={`
            min-w-0 overflow-hidden rounded-lg border border-border bg-card wrap-anywhere
        `}>
            <Table
                aria-label={labels.groupDetails.participants}
                className="max-md:block"
            >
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
                    const { email, name } = seat.participant
                    const hasDetails =
                        seat.cancellation != null ||
                        (seat.status === 'pending_payment' && seat.holdExpiresAt !== null)
                    return (
                        <TableBody key={seat.registrationId} aria-label={name || email} className={`
                                border-b border-border
                                last:border-0
                                max-md:block
                            `}>
                            <TableRow className={`
                                border-0
                                max-md:grid max-md:gap-2 max-md:p-4
                                max-md:[&>td]:p-0
                            `}>
                                <TableCell>
                                    <TypographyPreset as="strong" preset="label">
                                        {name}
                                    </TypographyPreset>
                                    <TypographyPreset as="p" preset="table-secondary" className="text-muted-foreground">{email}</TypographyPreset>
                                </TableCell>
                                <TableCell>
                                    <TypographyPreset
                                        as="span"
                                        preset="label"
                                        className="md:hidden"
                                    >
                                        {labels.groupDetails.seatPrice} ·{' '}
                                    </TypographyPreset>
                                    {eventPrice(seat, locale)}
                                </TableCell>
                                <TableCell>
                                    <PlaceStatus state={seatStates[seat.status]} locale={locale} />
                                </TableCell>
                                <TableCell className={`
                                    justify-items-start
                                    md:justify-items-end
                                `}>{seat.actions.cancel.allowed && <CabinetListCancellation locale={locale} participantName={name || email} registrationId={seat.registrationId} participantRow allowed onAccepted={onAccepted} />}</TableCell>
                            </TableRow>
                            {hasDetails && (
                                <TableRow className={`
                                    border-0
                                    max-md:block
                                `}>
                                    <TableCell colSpan={4} className={`
                                        space-y-2 pt-0
                                        max-md:block
                                    `}>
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

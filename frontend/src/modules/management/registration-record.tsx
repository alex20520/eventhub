import type { RegistrationHistoryPage } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { Badge } from '@repo/core/badge'
import { TypographyPreset } from '@repo/core/typography'
import Link from 'next/link'

import {
    RegistrationRecordDetails,
    RegistrationRecordGrid,
    RegistrationRecordHeader,
    RegistrationRecordHistory,
} from '#/components/eventhub/registration-record'
import { getMessages } from '#/i18n/messages'
import { eventPrice } from '#/modules/events/price'
import { historyFacts } from '#/modules/management/history-facts'
import { getHistoryMessages } from '#/modules/management/history-messages'
import { CancellationSnapshot } from '#/modules/registration/cancellation/snapshot'

export function ManagementRegistrationRecord({
    action,
    children,
    historyStartHref,
    locale,
    snapshot,
}: {
    action?: ReactNode
    children: ReactNode
    historyStartHref: string
    locale: Locale
    snapshot: RegistrationHistoryPage
}) {
    const { cabinet, management: labels } = getMessages(locale)
    const text = getHistoryMessages(locale)
    const seat = snapshot.registration
    const creation = snapshot.timeline.find(
        (fact) => fact.kind === 'registration' && fact.fromStatus === null,
    )
    let initiator: ReactNode = text.noCreation

    if (creation) {
        initiator =
            creation.actorId !== null ? (
                <TypographyPreset as="span" preset="technical-value">
                    {creation.actorId}
                </TypographyPreset>
            ) : (
                text.system
            )
    } else if (snapshot.pagination.page > 1) {
        initiator = (
            <Link
                href={historyStartHref}
                prefetch={false}
                className="inline-flex min-h-11 items-center text-primary underline"
            >
                {text.creationFact}
            </Link>
        )
    }

    const format = (date: string) =>
        new Intl.DateTimeFormat(locale, {
            dateStyle: 'medium',
            timeStyle: 'medium',
            timeZone: seat.event.timezone,
        }).format(new Date(date))
    const fields = [
        { label: labels.events, value: seat.event.title },
        {
            label: labels.eventDate,
            value: `${format(seat.event.startsAt)} · ${seat.event.timezone}`,
        },
        { label: labels.registeredAt, value: format(seat.createdAt) },
        {
            label: labels.seatGroup,
            value: (
                <TypographyPreset as="span" preset="technical-value">
                    {seat.registrationId}
                    <br />
                    {seat.groupId}
                </TypographyPreset>
            ),
        },
        { label: labels.price, value: eventPrice(seat, locale) },
        { label: text.initiator, value: initiator },
    ]
    return (
        <TypographyPreset as="div" preset="body" className="grid min-w-0 gap-6 wrap-anywhere">
            <RegistrationRecordHeader
                action={action}
                title={text.title}
                eyebrow={seat.registrationId}
                identity={
                    <>
                        {seat.participant.name} · {seat.participant.email}
                    </>
                }
                statuses={
                    <>
                        <section aria-label={labels.statusLabel}>
                            <Badge variant={seat.status === 'confirmed' ? 'success' : 'outline'}>
                                {labels.statuses[seat.status]}
                            </Badge>
                        </section>
                        {seat.payment?.map((payment) => (
                            <section
                                key={payment.paymentId}
                                aria-label={`${labels.payment} ${payment.paymentId}`}
                            >
                                <Badge
                                    variant={payment.status === 'succeeded' ? 'success' : 'outline'}
                                >
                                    {labels.paymentStates[payment.status]}
                                </Badge>
                            </section>
                        ))}
                        {seat.refund?.map((refund) => (
                            <section
                                key={refund.refundId}
                                aria-label={`${labels.refund} ${refund.refundId}`}
                            >
                                <Badge variant="info">
                                    {cabinet.cancellationResult.refundStatuses[refund.status]}
                                </Badge>
                            </section>
                        ))}
                    </>
                }
            />
            <RegistrationRecordGrid>
                <RegistrationRecordDetails
                    title={text.details}
                    fields={fields}
                    emphasis="label"
                    stackFieldsOnMobile
                >
                    <section aria-label={text.money} className="grid min-w-0 gap-3 border-t pt-4">
                        <div className="grid gap-2">
                            <TypographyPreset as="h4" preset="label">
                                {labels.payment}
                            </TypographyPreset>
                            {(seat.payment ?? []).length === 0 && (
                                <p className="text-muted-foreground">{labels.noOperations}</p>
                            )}
                            {seat.payment?.map((payment) => (
                                <div key={payment.paymentId} className="grid gap-1">
                                    <TypographyPreset as="span" preset="technical-value">
                                        {payment.paymentId}
                                    </TypographyPreset>
                                    <p>
                                        {labels.paymentStates[payment.status]} ·{' '}
                                        {eventPrice(payment, locale)}
                                    </p>
                                </div>
                            ))}
                        </div>
                        <div className="grid gap-2">
                            <TypographyPreset as="h4" preset="label">
                                {labels.refund}
                            </TypographyPreset>
                            {(seat.refund ?? []).length === 0 && (
                                <p className="text-muted-foreground">{labels.noOperations}</p>
                            )}
                            {seat.refund?.map((refund) => (
                                <div key={refund.refundId} className="grid gap-1">
                                    <TypographyPreset as="span" preset="technical-value">
                                        {refund.refundId}
                                    </TypographyPreset>
                                    <p>
                                        {cabinet.cancellationResult.refundStatuses[refund.status]} ·{' '}
                                        {eventPrice(refund, locale)}
                                    </p>
                                </div>
                            ))}
                            {seat.financial && (
                                <>
                                    <p>
                                        {cabinet.cancellationResult.outcomes[seat.financial.status]}
                                    </p>
                                    {seat.financial.reason !== null && (
                                        <p className="text-muted-foreground">
                                            {cabinet.cancellationResult.reason}:{' '}
                                            {
                                                cabinet.cancellationResult.reasons[
                                                    seat.financial.reason
                                                ]
                                            }
                                        </p>
                                    )}
                                </>
                            )}
                            {(seat.refund?.length ?? 0) > 0 && (
                                <p className="text-muted-foreground">{cabinet.place.refundPayer}</p>
                            )}
                        </div>
                    </section>
                    {seat.cancellation && (
                        <CancellationSnapshot cancellation={seat.cancellation} locale={locale} />
                    )}
                </RegistrationRecordDetails>
                <RegistrationRecordHistory
                    title={text.history}
                    facts={historyFacts(snapshot, locale)}
                >
                    {children}
                </RegistrationRecordHistory>
            </RegistrationRecordGrid>
        </TypographyPreset>
    )
}

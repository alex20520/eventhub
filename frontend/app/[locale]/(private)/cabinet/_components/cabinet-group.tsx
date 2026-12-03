import type { MyRegistrationGroup } from '@repo/api'

import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { eventPrice } from '#/modules/events/price'
import { CabinetActions } from '@/[locale]/(private)/cabinet/_components/cabinet-actions'
import { CabinetCancellation } from '@/[locale]/(private)/cabinet/_components/cabinet-cancellation'
import { CabinetSeatDetails } from '@/[locale]/(private)/cabinet/_components/cabinet-place'
import { CabinetReschedule } from '@/[locale]/(private)/cabinet/_components/cabinet-reschedule'

export function CabinetGroup({
    group,
    locale,
    onAccepted,
}: {
    group: MyRegistrationGroup
    locale: Locale
    onAccepted?: () => void
}) {
    const labels = getMessages(locale).cabinet

    return (
        <div className="grid min-w-0 gap-6 wrap-anywhere">
            <Card className="gap-4 p-5">
                <h2 className="font-display text-2xl">{group.event.title}</h2>
                <dl>
                    <dt className="text-sm text-muted-foreground">{labels.groupDetails.total}</dt>
                    <dd>{eventPrice(group, locale)}</dd>
                </dl>
                <CabinetReschedule event={group.event} locale={locale} />
            </Card>
            {group.isGroupAuthor ? (
                <Link
                    href={localizedPath(
                        `/registration-groups/${encodeURIComponent(group.groupId)}/result`,
                        locale,
                    )}
                    prefetch={false}
                    className={buttonVariants({
                        variant: 'outline',
                        className: 'justify-self-start whitespace-normal',
                    })}
                >
                    {getMessages(locale).paymentResult.open}
                </Link>
            ) : null}
            <ul aria-label={labels.groupDetails.participants} className="grid min-w-0 gap-8">
                {group.seats.map((seat) => (
                    <li key={seat.registrationId} className="min-w-0">
                        <article aria-label={seat.participant.name} className="grid min-w-0 gap-4">
                            <Link
                                href={localizedPath(
                                    `/cabinet/registrations/${encodeURIComponent(seat.registrationId)}`,
                                    locale,
                                )}
                                prefetch={false}
                                aria-label={`${labels.viewDetails}: ${seat.participant.name}`}
                                className={buttonVariants({
                                    variant: 'outline',
                                    className: 'justify-self-start whitespace-normal',
                                })}
                            >
                                {labels.viewDetails}
                            </Link>
                            <CabinetSeatDetails
                                item={seat}
                                locale={locale}
                                timezone={group.event.timezone}
                            />
                            <CabinetActions
                                actions={seat.actions}
                                isGroupAuthor={group.isGroupAuthor}
                                locale={locale}
                            />

                            <CabinetCancellation
                                allowed={seat.actions.cancel.allowed}
                                registrationId={seat.registrationId}
                                locale={locale}
                                onAccepted={onAccepted}
                            />
                        </article>
                    </li>
                ))}
            </ul>
        </div>
    )
}

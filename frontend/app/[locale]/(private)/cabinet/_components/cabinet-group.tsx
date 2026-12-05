import type { MyRegistrationGroup } from '@repo/api'
import type { ReactNode } from 'react'

import type { Locale } from '#/i18n/messages'

import { TypographyPreset } from '@repo/core/typography'

import {
    RegistrationRecordDetails,
    RegistrationRecordHeader,
} from '#/components/eventhub/registration-record'
import { getMessages } from '#/i18n/messages'
import { cabinetEventFields } from '#/modules/cabinet/event-fields'
import { eventPrice } from '#/modules/events/price'
import { CabinetActions } from '@/[locale]/(private)/cabinet/_components/cabinet-actions'
import { CabinetFinancialBadges } from '@/[locale]/(private)/cabinet/_components/cabinet-financial-badges'
import { CabinetPlaceBack } from '@/[locale]/(private)/cabinet/_components/cabinet-place-record'
import { CabinetReschedule } from '@/[locale]/(private)/cabinet/_components/cabinet-reschedule'
import { GroupFinances } from '@/[locale]/(private)/cabinet/_components/group-finances'
import { ParticipantsTable } from '@/[locale]/(private)/cabinet/_components/participants-table'

export function CabinetGroup({
    group,
    locale,
    onAccepted,
    paymentNotice,
    refreshButton,
}: {
    group: MyRegistrationGroup
    locale: Locale
    paymentNotice?: ReactNode
    refreshButton?: ReactNode
    onAccepted?: () => void
}) {
    const labels = getMessages(locale).cabinet

    const payable = group.isGroupAuthor
        ? group.seats.find((seat) => seat.actions.pay?.allowed)
        : undefined
    const count = group.seats.length
    const plural = new Intl.PluralRules(locale).select(count)
    const representative = labels.groupDetails.representativeParticipants
    const countLabel =
        plural === 'one' || plural === 'few' ? representative[plural] : representative.other
    const identity = countLabel.replace('{count}', String(count))
    const fields = [
        {
            label: getMessages(locale).registration.groupId,
            value: (
                <TypographyPreset as="span" preset="technical-value">
                    {group.groupId}
                </TypographyPreset>
            ),
        },
        ...cabinetEventFields(group.event, locale),
        { label: labels.groupDetails.total, value: eventPrice(group, locale) },
    ]

    return (
        <div className="grid min-w-0 gap-6 wrap-anywhere">
            <RegistrationRecordHeader
                title={group.event.title}
                back={<CabinetPlaceBack locale={locale} />}
                identity={identity}
                statuses={<CabinetFinancialBadges seats={group.seats} locale={locale} />}
                action={
                    payable !== undefined ? (
                        <CabinetActions
                            actions={payable.actions}
                            locale={locale}
                            isGroupAuthor
                            paymentOnly
                            showAmount
                        />
                    ) : undefined
                }
            />
            {paymentNotice}
            <RegistrationRecordDetails title={labels.placeRecord.details} fields={fields}>
                <CabinetReschedule event={group.event} locale={locale} />
                {!group.event.published ? <p>{getMessages(locale).event.unpublished}</p> : null}
            </RegistrationRecordDetails>
            {refreshButton}
            <ParticipantsTable
                seats={group.seats}
                timezone={group.event.timezone}
                locale={locale}
                onAccepted={onAccepted}
            />
            <GroupFinances group={group} locale={locale} />
        </div>
    )
}

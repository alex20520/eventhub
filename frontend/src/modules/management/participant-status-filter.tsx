'use client'

import type { Locale } from '#/i18n/messages'
import type { Scope } from '#/modules/management/participant-query'

import {
    Combobox,
    ComboboxChip,
    ComboboxChips,
    ComboboxChipsInput,
    ComboboxContent,
    ComboboxEmpty,
    ComboboxItem,
    ComboboxList,
    ComboboxTrigger,
    ComboboxValue,
} from '@repo/core/combobox'
import { TypographyPreset } from '@repo/core/typography'
import { useId, useRef } from 'react'

import { getMessages } from '#/i18n/messages'
import { participantHref, statuses } from '#/modules/management/participant-query'

const options = [...statuses, 'all'] as const

type Status = (typeof options)[number]

export function ParticipantStatusFilter({
    eventId,
    locale,
    scope,
    status,
}: {
    eventId: string
    locale: Locale
    scope: Scope
    status: string
}) {
    const labels = getMessages(locale).management
    const id = useId()
    const anchor = useRef<HTMLDivElement>(null)
    const selected = statuses.filter((value) => status.split(',').includes(value))
    const label = (value: Status) => (value === 'all' ? labels.all : labels.statuses[value])

    function navigate(next: string) {
        if (next !== status) {
            globalThis.history.pushState(null, '', participantHref(scope, locale, eventId, 1, next))
        }
    }

    function change(values: Status[]) {
        const allSelected = values.includes('all') && status !== 'all'
        navigate(
            allSelected
                ? 'all'
                : statuses.filter((value) => values.includes(value)).join(',') || 'all',
        )
    }

    return (
        <div className="flex min-w-0 flex-wrap items-end gap-2">
            <div className={`
                grid w-full min-w-0 gap-2
                sm:max-w-xl
            `}>
                <TypographyPreset as="label" htmlFor={id} preset="label">
                    {labels.statusLabel}
                </TypographyPreset>
                <Combobox
                    items={options}
                    value={status === 'all' ? ['all'] : selected}
                    itemToStringLabel={label}
                    multiple
                    onValueChange={change}
                >
                    <ComboboxChips ref={anchor}>
                        <ComboboxValue>
                            {selected.map((value) => (
                                <ComboboxChip
                                    key={value}
                                    removeLabel={labels.removeStatus.replace(
                                        '{status}',
                                        label(value),
                                    )}
                                >
                                    {label(value)}
                                </ComboboxChip>
                            ))}
                        </ComboboxValue>
                        <ComboboxChipsInput
                            id={id}
                            placeholder={status === 'all' ? labels.all : labels.addStatus}
                        />
                        <ComboboxTrigger aria-label={labels.chooseStatuses} />
                    </ComboboxChips>
                    <ComboboxContent anchor={anchor}>
                        <ComboboxEmpty>{labels.noStatuses}</ComboboxEmpty>
                        <ComboboxList>
                            {(value: Status) => (
                                <ComboboxItem key={value} value={value}>
                                    {label(value)}
                                </ComboboxItem>
                            )}
                        </ComboboxList>
                    </ComboboxContent>
                </Combobox>
            </div>
        </div>
    )
}

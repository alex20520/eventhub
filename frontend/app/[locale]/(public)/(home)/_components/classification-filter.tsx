'use client'

import type { EventClassification } from '@repo/api'

import { cn } from '@repo/core/cn'
import { selectControlVariants } from '@repo/core/select/variants'
import { TypographyPreset } from '@repo/core/typography'
import { ChevronDownIcon } from 'lucide-react'

export function ClassificationFilter({
    allLabel,
    choices,
    disabled,
    kind,
    label,
    onChange,
    selected,
}: {
    allLabel: string
    choices: EventClassification[]
    disabled?: boolean
    kind: 'city' | 'topic'
    label: string
    selected: string
    onChange: (value: string) => void
}) {
    const value = selected
    return (
        <TypographyPreset
            as="label"
            preset="label"
            className="flex min-w-0 flex-1 flex-col gap-1"
            htmlFor={`catalog-${kind}`}
        >
            {label}
            <span className="relative block min-w-0">
                <select
                    className={cn(
                        selectControlVariants({ size: 'default' }),
                        'peer w-full max-w-full appearance-none pr-10',
                    )}
                    id={`catalog-${kind}`}
                    name={value === '' ? undefined : kind}
                    value={value}
                    disabled={disabled}
                    onChange={(event) => onChange(event.target.value)}
                >
                    <option value="">{allLabel}</option>
                    {value !== '' && !choices.some(({ code }) => code === value) ? (
                        <option value={value}>{value}</option>
                    ) : null}
                    {choices.map(({ code, name }) => (
                        <option key={code} value={code}>
                            {name}
                        </option>
                    ))}
                </select>
                <ChevronDownIcon aria-hidden="true" className={`
                    pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2
                    peer-disabled:opacity-50
                `} />
            </span>
        </TypographyPreset>
    )
}

'use client'

import type { EventClassification } from '@repo/api'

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
        <label
            className="flex min-w-0 flex-1 flex-col gap-1 text-xs font-bold"
            htmlFor={`catalog-${kind}`}
        >
            {label}
            <span className="relative block min-w-0">
                <select className={`
                    peer h-12 w-full max-w-full min-w-0 appearance-none rounded-md border
                    border-input bg-card pr-10 pl-3 text-sm
                    disabled:cursor-not-allowed disabled:opacity-50
                `} id={`catalog-${kind}`} name={value === '' ? undefined : kind} value={value} disabled={disabled} onChange={(event) => onChange(event.target.value)}>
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
        </label>
    )
}

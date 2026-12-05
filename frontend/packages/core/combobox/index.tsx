'use client'

import type { ComponentPropsWithRef } from 'react'

import { Combobox as ComboboxPrimitive } from '@base-ui/react/combobox'
import { CheckIcon, ChevronDownIcon, XIcon } from 'lucide-react'

import { Button } from '../button'
import { cn } from '../cn'
import { typographyPresetVariants } from '../typography/preset-variants'

export const Combobox = ComboboxPrimitive.Root
export const ComboboxValue = ComboboxPrimitive.Value

export function ComboboxChips({
    className,
    ...props
}: ComponentPropsWithRef<typeof ComboboxPrimitive.Chips>) {
    return <ComboboxPrimitive.Chips data-slot="combobox-chips" className={cn(`
        flex min-h-12 min-w-0 flex-wrap items-center gap-1.5 rounded-md border border-input bg-card
        p-1.5 shadow-xs
        focus-within:border-ring focus-within:ring-3 focus-within:ring-ring/50
        dark:bg-input/30
    `, typographyPresetVariants({ preset: 'body' }), className)} {...props} />
}

export function ComboboxChip({
    children,
    className,
    removeLabel,
    ...props
}: ComboboxPrimitive.Chip.Props & { removeLabel: string }) {
    return (
        <ComboboxPrimitive.Chip data-slot="combobox-chip" className={cn(`
            flex max-w-full items-center gap-1 rounded-sm bg-muted pl-2 text-foreground
        `, typographyPresetVariants({ preset: 'body' }), className)} {...props}>
            <span className="min-w-0 wrap-break-word">{children}</span>
            <ComboboxPrimitive.ChipRemove
                data-slot="combobox-chip-remove"
                aria-label={removeLabel}
                render={<Button type="button" variant="ghost" size="icon" />}
            >
                <XIcon aria-hidden="true" />
            </ComboboxPrimitive.ChipRemove>
        </ComboboxPrimitive.Chip>
    )
}

export function ComboboxChipsInput({ className, ...props }: ComboboxPrimitive.Input.Props) {
    return <ComboboxPrimitive.Input data-slot="combobox-chip-input" className={cn(`
        min-h-9 min-w-16 flex-1 bg-transparent px-1 text-base outline-none
        placeholder:text-muted-foreground
        md:text-sm
    `, className)} {...props} />
}

export function ComboboxTrigger(props: ComboboxPrimitive.Trigger.Props) {
    return (
        <ComboboxPrimitive.Trigger
            data-slot="combobox-trigger"
            render={<Button type="button" variant="ghost" size="icon" />}
            {...props}
        >
            <ChevronDownIcon aria-hidden="true" />
        </ComboboxPrimitive.Trigger>
    )
}

export function ComboboxContent({
    anchor,
    children,
    className,
    ...props
}: ComboboxPrimitive.Popup.Props & Pick<ComboboxPrimitive.Positioner.Props, 'anchor'>) {
    return (
        <ComboboxPrimitive.Portal>
            <ComboboxPrimitive.Positioner
                anchor={anchor}
                sideOffset={6}
                align="start"
                className="isolate z-50"
            >
                <ComboboxPrimitive.Popup data-slot="combobox-content" className={cn(`
                    max-h-(--available-height) w-(--anchor-width) max-w-(--available-width)
                    overflow-y-auto overscroll-contain rounded-md bg-popover text-popover-foreground
                    shadow-md ring-1 ring-foreground/10
                `, typographyPresetVariants({ preset: 'body' }), className)} {...props}>
                    {children}
                </ComboboxPrimitive.Popup>
            </ComboboxPrimitive.Positioner>
        </ComboboxPrimitive.Portal>
    )
}

export function ComboboxList({ className, ...props }: ComboboxPrimitive.List.Props) {
    return (
        <ComboboxPrimitive.List
            data-slot="combobox-list"
            className={cn('scroll-py-1 p-1', className)}
            {...props}
        />
    )
}

export function ComboboxItem({ children, className, ...props }: ComboboxPrimitive.Item.Props) {
    return (
        <ComboboxPrimitive.Item data-slot="combobox-item" className={cn(`
            relative flex min-h-11 w-full cursor-default items-center rounded-sm py-2 pr-8 pl-2
            outline-hidden select-none
            data-highlighted:bg-accent data-highlighted:text-accent-foreground
            data-disabled:pointer-events-none data-disabled:opacity-50
        `, typographyPresetVariants({ preset: 'body' }), className)} {...props}>
            {children}
            <ComboboxPrimitive.ItemIndicator className="pointer-events-none absolute right-2">
                <CheckIcon aria-hidden="true" className="size-4" />
            </ComboboxPrimitive.ItemIndicator>
        </ComboboxPrimitive.Item>
    )
}

export function ComboboxEmpty({ className, ...props }: ComboboxPrimitive.Empty.Props) {
    return (
        <ComboboxPrimitive.Empty
            data-slot="combobox-empty"
            className={cn(
                typographyPresetVariants({ preset: 'body' }),
                'px-3 py-2 text-muted-foreground',
                className,
            )}
            {...props}
        />
    )
}

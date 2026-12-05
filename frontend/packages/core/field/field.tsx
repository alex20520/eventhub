'use client'

import type { VariantProps } from 'class-variance-authority'
import type { ComponentProps, ReactNode } from 'react'

import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { cva } from 'class-variance-authority'
import { useMemo } from 'react'

import { cn } from '../cn'
import { Label } from '../label'
import { Separator } from '../separator'

export function FieldSet({ className, ...props }: ComponentProps<'fieldset'>) {
    return <fieldset data-slot="field-set" className={cn(`
        flex flex-col gap-4
        has-[>[data-slot=checkbox-group]]:gap-3
        has-[>[data-slot=radio-group]]:gap-3
    `, className)} {...props} />
}

export function FieldLegend({
    className,
    variant = 'legend',
    ...props
}: ComponentProps<'legend'> & { variant?: 'label' | 'legend' }) {
    return (
        <legend
            data-slot="field-legend"
            data-variant={variant}
            className={cn(typographyPresetVariants({ preset: 'label' }), 'mb-1.5', className)}
            {...props}
        />
    )
}

export function FieldGroup({ className, ...props }: ComponentProps<'div'>) {
    return <div data-slot="field-group" className={cn(`
        group/field-group @container/field-group flex w-full flex-col gap-5
        data-[slot=checkbox-group]:gap-3
        *:data-[slot=field-group]:gap-4
    `, className)} {...props} />
}

const fieldVariants = cva(`
    group/field flex w-full gap-2
    data-[invalid=true]:text-destructive
`, {
    variants: {
        orientation: {
            vertical: `
                flex-col
                *:w-full
                [&>.sr-only]:w-auto
            `,
            horizontal: `
                flex-row items-center
                has-[>[data-slot=field-content]]:items-start
                *:data-[slot=field-label]:flex-auto
                has-[>[data-slot=field-content]]:[&>[role=checkbox],[role=radio]]:mt-px
            `,
            responsive: `
                flex-col
                *:w-full
                @md/field-group:flex-row @md/field-group:items-center
                @md/field-group:*:w-auto
                @md/field-group:has-[>[data-slot=field-content]]:items-start
                @md/field-group:*:data-[slot=field-label]:flex-auto
                [&>.sr-only]:w-auto
                @md/field-group:has-[>[data-slot=field-content]]:[&>[role=checkbox],[role=radio]]:mt-px
            `,
        },
    },
    defaultVariants: {
        orientation: 'vertical',
    },
})

export function Field({
    className,
    orientation = 'vertical',
    ...props
}: ComponentProps<'div'> & VariantProps<typeof fieldVariants>) {
    return (
        <div
            role="group"
            data-slot="field"
            data-orientation={orientation}
            className={cn(fieldVariants({ orientation }), className)}
            {...props}
        />
    )
}

export function FieldContent({ className, ...props }: ComponentProps<'div'>) {
    return (
        <div
            data-slot="field-content"
            className={cn(
                typographyPresetVariants({ preset: 'body' }),
                'group/field-content flex flex-1 flex-col gap-0.5',
                className,
            )}
            {...props}
        />
    )
}

export function FieldLabel({ className, ...props }: ComponentProps<typeof Label>) {
    return <Label data-slot="field-label" className={cn(`
        group/field-label peer/field-label flex w-fit gap-2
        group-data-[disabled=true]/field:opacity-50
        has-data-checked:border-primary/30 has-data-checked:bg-primary/5
        has-[>[data-slot=field]]:rounded-lg has-[>[data-slot=field]]:border
        *:data-[slot=field]:p-2.5
        dark:has-data-checked:border-primary/20 dark:has-data-checked:bg-primary/10
    `, 'has-[>[data-slot=field]]:w-full has-[>[data-slot=field]]:flex-col', className)} {...props} />
}

export function FieldTitle({ className, ...props }: ComponentProps<'div'>) {
    return (
        <div data-slot="field-label" className={cn(typographyPresetVariants({ preset: 'label' }), `
        flex w-fit items-center gap-2
        group-data-[disabled=true]/field:opacity-50
    `, className)} {...props} />
    )
}

export function FieldDescription({ className, ...props }: ComponentProps<'p'>) {
    return (
        <p
            data-slot="field-description"
            className={cn(typographyPresetVariants({ preset: 'body' }), `
                text-left text-muted-foreground
                group-has-data-horizontal/field:text-balance
                last:mt-0
                nth-last-2:-mt-1
                [&>a]:underline [&>a]:underline-offset-4
                [&>a:hover]:text-primary
                [[data-variant=legend]+&]:-mt-1.5
            `, className)}
            {...props}
        />
    )
}

export function FieldSeparator({
    children,
    className,
    ...props
}: ComponentProps<'div'> & {
    children?: ReactNode
}) {
    const hasChildren = Boolean(children)

    return (
        <div
            data-slot="field-separator"
            data-content={hasChildren}
            className={cn(typographyPresetVariants({ preset: 'body' }), `
      relative -my-2 h-5
      group-data-[variant=outline]/field-group:-mb-2
    `, className)}
            {...props}
        >
            <Separator className="absolute inset-0 top-1/2" />
            {hasChildren ? (
                <span className={`
                    relative mx-auto block w-fit bg-background px-2 text-muted-foreground
                `} data-slot="field-separator-content">
                    {children}
                </span>
            ) : (
                children
            )}
        </div>
    )
}

export function FieldError({
    children,
    className,
    errors,
    ...props
}: ComponentProps<'div'> & {
    errors?: ({ message?: string } | undefined)[]
}) {
    const content = useMemo((): ReactNode => {
        const hasChildren = Boolean(children)

        if (hasChildren) {
            return children
        }

        if (errors === undefined || errors.length === 0) {
            return null
        }

        const uniqueErrors = [...new Map(errors.map((error) => [error?.message, error])).values()]

        if (uniqueErrors?.length === 1) {
            return uniqueErrors[0]?.message
        }

        return (
            <ul className="ml-4 flex list-disc flex-col gap-1">
                {uniqueErrors.map((error) => {
                    const message = error?.message

                    return message === undefined || message === '' ? null : (
                        <li key={message}>{message}</li>
                    )
                })}
            </ul>
        )
    }, [children, errors])

    const hasContent = Boolean(content)

    if (!hasContent) {
        return null
    }

    return (
        <div
            role="alert"
            data-slot="field-error"
            className={cn(
                typographyPresetVariants({ preset: 'body' }),
                'text-destructive',
                className,
            )}
            {...props}
        >
            {content}
        </div>
    )
}

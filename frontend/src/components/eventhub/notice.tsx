import type { VariantProps } from 'class-variance-authority'
import type { LucideIcon } from 'lucide-react'
import type { ComponentProps, ReactNode } from 'react'

import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { cva } from 'class-variance-authority'
import { CircleCheck, Info, TriangleAlert } from 'lucide-react'

import { cn } from '#/utils/cn'

const noticeVariants = cva(`flex min-w-0 items-start gap-3 rounded-md border p-4`, {
    variants: {
        variant: {
            info: 'border-info/25 bg-info-soft text-info',
            warning: 'border-warning/25 bg-warning-soft text-warning',
            success: 'border-success/25 bg-success-soft text-success',
            danger: 'border-destructive/25 bg-destructive-soft text-destructive',
        },
    },
    defaultVariants: { variant: 'info' },
})

const icons = { info: Info, warning: TriangleAlert, success: CircleCheck, danger: TriangleAlert }

export function Notice({
    children,
    className,
    icon,
    title,
    variant = 'info',
    ...props
}: Omit<ComponentProps<'div'>, 'title'> &
    VariantProps<typeof noticeVariants> & {
        icon?: LucideIcon
        title: ReactNode
    }) {
    const Icon = icon ?? icons[variant ?? 'info']

    return (
        <div
            {...props}
            className={cn(
                typographyPresetVariants({ preset: 'body' }),
                noticeVariants({ variant }),
                className,
            )}
        >
            <Icon aria-hidden="true" className="mt-px size-5 shrink-0" strokeWidth={1.8} />
            <div className="min-w-0 wrap-anywhere">
                <strong
                    className={cn(typographyPresetVariants({ preset: 'label' }), 'text-foreground')}
                >
                    {title}
                </strong>
                <div>{children}</div>
            </div>
        </div>
    )
}

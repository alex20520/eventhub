'use client'

import type { VariantProps } from 'class-variance-authority'

import { Button as ButtonPrimitive } from '@base-ui/react/button'
import { LoaderCircleIcon } from 'lucide-react'

import { cn } from '../cn'
import { buttonVariants } from './variants'

export function Button({
    children,
    className,
    disabled,
    loading = false,
    size = 'default',
    variant = 'default',
    ...props
}: ButtonPrimitive.Props & VariantProps<typeof buttonVariants> & { loading?: boolean }) {
    return (
        <ButtonPrimitive
            data-slot="button"
            className={cn(buttonVariants({ variant, size, className }))}
            {...props}
            disabled={disabled || loading}
            aria-busy={loading || props['aria-busy']}
        >
            {loading && (
                <LoaderCircleIcon
                    aria-hidden="true"
                    className={`
                        absolute right-0.5 bottom-0.5 size-2.5
                        motion-safe:animate-spin
                    `}
                />
            )}
            {children}
        </ButtonPrimitive>
    )
}

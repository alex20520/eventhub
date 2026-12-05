'use client'

import type { VariantProps } from 'class-variance-authority'

import { Button as ButtonPrimitive } from '@base-ui/react/button'

import { cn } from '../cn'
import { Spinner } from '../spinner'
import { buttonVariants } from './variants'

export function Button({
    children,
    className,
    disabled,
    loading = false,
    size = 'default',
    typography = 'label',
    variant = 'default',
    ...props
}: ButtonPrimitive.Props & VariantProps<typeof buttonVariants> & { loading?: boolean }) {
    return (
        <ButtonPrimitive
            data-slot="button"
            className={cn(buttonVariants({ variant, size, typography, className }))}
            {...props}
            disabled={disabled || loading}
            aria-busy={loading || props['aria-busy']}
        >
            {children}
            {loading && <Spinner className={`
                    pointer-events-none absolute top-1/2 right-0.5 size-3 -translate-y-1/2
                `} />}
        </ButtonPrimitive>
    )
}

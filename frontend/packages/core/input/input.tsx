import { Input as InputPrimitive } from '@base-ui/react/input'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { cva } from 'class-variance-authority'
import * as React from 'react'

import { cn } from '../cn'

const inputSizeVariants = cva('', {
    variants: {
        size: {
            default: 'h-12',
            sm: 'h-10',
        },
    },
})

export function Input({
    className,
    size = 'default',
    type,
    ...props
}: Omit<React.ComponentProps<'input'>, 'size'> & { size?: 'default' | 'sm' | number }) {
    const visualSize = typeof size === 'number' ? 'default' : size

    // На мобильном 16 px сохраняют удобный ввод без увеличения страницы браузером.
    return (
        <InputPrimitive
            type={type}
            size={typeof size === 'number' ? size : undefined}
            data-slot="input"
            data-size={visualSize}
            className={cn(typographyPresetVariants({ preset: 'body' }), `
                w-full min-w-0 rounded-md border border-input bg-card px-3 py-2 shadow-xs
                transition-colors
                file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-foreground
                file:[font:inherit]
                placeholder:text-muted-foreground
                enabled:hover:border-muted-foreground
                disabled:cursor-not-allowed disabled:opacity-50
                aria-invalid:border-destructive aria-invalid:bg-destructive-soft
                max-md:text-base/6
                dark:bg-input/30
                dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40
            `, inputSizeVariants({ size: visualSize }), className)}
            {...props}
        />
    )
}

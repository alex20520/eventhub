import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import * as React from 'react'

import { cn } from '../cn'

export function Textarea({ className, ...props }: React.ComponentProps<'textarea'>) {
    // На мобильном 16 px сохраняют удобный ввод без увеличения страницы браузером.
    return (
        <textarea data-slot="textarea" className={cn(typographyPresetVariants({ preset: 'body' }), `
            flex field-sizing-content min-h-16 w-full rounded-md border border-input bg-transparent
            px-2.5 py-2 shadow-xs transition-[color,box-shadow]
            placeholder:text-muted-foreground
            disabled:cursor-not-allowed disabled:opacity-50
            aria-invalid:border-destructive aria-invalid:ring-[3px] aria-invalid:ring-destructive/20
            max-md:text-base/6
            dark:bg-input/30
            dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40
        `, className)} {...props} />
    )
}

import { Input as InputPrimitive } from '@base-ui/react/input'
import * as React from 'react'

import { cn } from '../cn'

export function Input({ className, type, ...props }: React.ComponentProps<'input'>) {
    return <InputPrimitive type={type} data-slot="input" className={cn(`
        h-12 w-full min-w-0 rounded-md border border-input bg-card px-3 py-2 text-base shadow-xs
        transition-colors
        file:inline-flex file:h-7 file:border-0 file:bg-transparent file:text-sm file:font-medium
        file:text-foreground
        placeholder:text-muted-foreground
        enabled:hover:border-muted-foreground
        disabled:cursor-not-allowed disabled:opacity-50
        aria-invalid:border-destructive aria-invalid:bg-destructive-soft
        md:text-sm
        dark:bg-input/30
        dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40
    `, className)} {...props} />
}

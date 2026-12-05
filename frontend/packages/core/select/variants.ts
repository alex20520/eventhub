import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { cva } from 'class-variance-authority'

export const selectControlVariants = cva([typographyPresetVariants({ preset: 'body' }), `
    min-w-0 rounded-md border border-input bg-transparent py-2 pr-2 pl-2.5 whitespace-nowrap
    shadow-xs transition-[color,box-shadow]
    disabled:cursor-not-allowed disabled:opacity-50
    aria-invalid:border-destructive aria-invalid:ring-[3px] aria-invalid:ring-destructive/20
    dark:bg-input/30
    dark:hover:bg-input/50
    dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40
`], {
    variants: {
        size: {
            default: 'h-12',
            sm: 'h-10',
        },
    },
    defaultVariants: {
        size: 'default',
    },
})

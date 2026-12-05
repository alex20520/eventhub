import { cva } from 'class-variance-authority'

import { typographyPresetVariants } from '../typography/preset-variants'

export const badgeVariants = cva(`
    group/badge inline-flex min-h-6 w-fit max-w-full items-center justify-center gap-1 rounded-full
    border border-transparent px-2.5 py-0.5 wrap-break-word transition-colors
    in-data-[slot=table]:[font-size:inherit] in-data-[slot=table]:leading-[inherit]
    has-data-[icon=inline-end]:pr-1.5
    has-data-[icon=inline-start]:pl-1.5
    aria-invalid:border-destructive aria-invalid:ring-destructive/20
    dark:aria-invalid:ring-destructive/40
    [&>svg]:pointer-events-none [&>svg]:size-3!
`, {
    defaultVariants: {
        typography: 'label',
        variant: 'default',
    },
    variants: {
        typography: {
            label: typographyPresetVariants({ preset: 'label' }),
            inherit: 'font-sans [font-size:inherit] leading-[inherit] font-bold',
        },
        variant: {
            default: `
                bg-primary text-primary-foreground
                [a]:hover:bg-primary/80
            `,
            destructive: `
                bg-destructive-soft text-destructive
                focus-visible:ring-destructive/20
                dark:bg-destructive/20
                dark:focus-visible:ring-destructive/40
                [a]:hover:bg-destructive/20
            `,
            ghost: `
                hover:bg-muted hover:text-muted-foreground
                dark:hover:bg-muted/50
            `,
            link: `
                text-primary underline-offset-4
                hover:underline
            `,
            outline: `
      border-border text-foreground
      [a]:hover:bg-muted [a]:hover:text-muted-foreground
    `,
            secondary: `
                bg-secondary text-secondary-foreground
                [a]:hover:bg-secondary/80
            `,
            success: 'bg-success-soft text-success',
            warning: 'bg-warning-soft text-warning',
            info: 'bg-info-soft text-info',
        },
    },
})

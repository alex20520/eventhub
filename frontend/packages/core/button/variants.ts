import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { cva } from 'class-variance-authority'

export const buttonVariants = cva(`
    group/button relative inline-flex shrink-0 items-center justify-center rounded-sm border
    border-transparent bg-clip-padding transition-colors select-none
    enabled:cursor-pointer
    disabled:cursor-not-allowed disabled:opacity-50
    aria-invalid:border-destructive aria-invalid:ring-[3px] aria-invalid:ring-destructive/20
    dark:aria-invalid:border-destructive/50 dark:aria-invalid:ring-destructive/40
    [&_svg]:pointer-events-none [&_svg]:shrink-0
    [&_svg:not([class*='size-'])]:size-4
`, {
    variants: {
        typography: {
            label: [
                typographyPresetVariants({ preset: 'label' }),
                'max-w-full min-w-0 text-center wrap-anywhere whitespace-normal',
            ],
            // Экраны 404 и 500 сохраняют оформление до миграции.
            legacy: 'text-sm font-bold whitespace-nowrap',
        },
        variant: {
            default: `
                bg-primary text-primary-foreground shadow-[0_3px_0_var(--action-active)]
                not-disabled:not-aria-disabled:hover:bg-primary-hover
                enabled:active:translate-y-px enabled:active:bg-primary-active
                enabled:active:shadow-none
                disabled:shadow-none
            `,
            outline: `
                border-input bg-card shadow-xs
                not-disabled:not-aria-disabled:hover:bg-muted
                enabled:active:border-foreground/50
                aria-expanded:bg-muted aria-expanded:text-foreground
                dark:border-input dark:bg-input/30
                dark:not-disabled:not-aria-disabled:hover:bg-input/50
            `,
            secondary: `
                bg-secondary text-secondary-foreground
                enabled:hover:bg-secondary/85
                enabled:active:bg-secondary/75
                aria-expanded:bg-secondary aria-expanded:text-secondary-foreground
            `,
            ghost: `
                not-disabled:not-aria-disabled:hover:bg-muted
                enabled:active:bg-accent
                aria-expanded:bg-muted aria-expanded:text-foreground
                dark:not-disabled:not-aria-disabled:hover:bg-muted/50
            `,
            destructive: `
                bg-destructive-soft text-destructive
                enabled:hover:bg-destructive/15
                enabled:active:bg-destructive/20
                dark:bg-destructive/20
                dark:hover:bg-destructive/30
            `,
            'destructive-ghost': `
                text-destructive
                not-disabled:not-aria-disabled:hover:bg-destructive/15
                enabled:active:bg-destructive/20
                dark:not-disabled:not-aria-disabled:hover:bg-destructive/20
                dark:enabled:active:bg-destructive/30
            `,
            link: `
                text-primary-hover underline-offset-4
                enabled:hover:underline
                enabled:active:text-primary-active
            `,
        },
        size: {
            default: `
                min-h-12 gap-2 px-4 py-2.5
                has-data-[icon=inline-end]:pr-2
                has-data-[icon=inline-start]:pl-2
            `,
            xs: `
                h-6 gap-1 px-2
                has-data-[icon=inline-end]:pr-1.5
                has-data-[icon=inline-start]:pl-1.5
                [&_svg:not([class*='size-'])]:size-3
            `,
            sm: `
                min-h-10 gap-1.5 px-3 py-2
                has-data-[icon=inline-end]:pr-1.5
                has-data-[icon=inline-start]:pl-1.5
            `,
            lg: `
                min-h-14 gap-2 px-6 py-3
                has-data-[icon=inline-end]:pr-3
                has-data-[icon=inline-start]:pl-3
            `,
            icon: 'size-9',
            'icon-xs': `
                size-6
                [&_svg:not([class*='size-'])]:size-3
            `,
            'icon-sm': `size-8`,
            'icon-lg': 'size-10',
        },
    },
    defaultVariants: {
        typography: 'label',
        variant: 'default',
        size: 'default',
    },
})

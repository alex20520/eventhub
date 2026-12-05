import { buttonVariants } from '@repo/core/button/variants'
import { cn } from '@repo/core/cn'
import { typographyPresetVariants } from '@repo/core/typography/preset-variants'
import { cva } from 'class-variance-authority'

export const headerSignInClassName = cn(
    buttonVariants({
        variant: 'outline',
        size: 'sm',
        className: `
        hidden rounded-(--eventhub-radius-pill) text-foreground
        min-[901px]:inline-flex
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:h-10.5
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:min-h-0
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:border-border
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:bg-card
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:px-4
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:py-0
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:gap-[normal]
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:bg-clip-border
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:text-start
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:whitespace-nowrap
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:wrap-normal
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:shadow-none
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:hover:border-input
        [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:hover:bg-(--neutral-soft)
    `,
    }),
)

/** Сохраняет оболочку 404/500, исключая скрытые деревья Next Activity, в том числе для портала меню. */
export const headerMenuItemVariants = cva([typographyPresetVariants({ preset: 'label' }), `
    flex min-h-11 cursor-pointer items-center gap-2 rounded-sm px-3 py-2 outline-none
    data-highlighted:bg-muted
    [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:min-h-0
    [body:has([data-eventhub-system-state]:not([hidden],[hidden]_*,[style*="display:_none"],[style*="display:_none"]_*))_&]:font-semibold
`])

export const headerIconButtonVariants = cva(`
    size-9.5 flex-none cursor-pointer place-items-center rounded-full border
    transition-[border-color,background] duration-(--motion-fast) ease-[ease]
    hover:border-input hover:bg-(--neutral-soft)
    md:size-10.5
`, {
    variants: {
        variant: {
            default: 'inline-grid border-border bg-card',
            cabinet: `inline-grid border-transparent bg-(--poster-lime) text-[#26301a]`,
        },
    },
    defaultVariants: {
        variant: 'default',
    },
})

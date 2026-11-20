import { cva } from 'class-variance-authority'

export const headerIconButtonVariants = cva(`
    size-9.5 flex-none cursor-pointer place-items-center rounded-full border
    transition-[border-color,background] duration-(--motion-fast) ease-[ease]
    hover:border-input hover:bg-(--neutral-soft)
    md:size-10.5
`, {
    variants: {
        variant: {
            default: 'inline-grid border-border bg-card',
            cabinet: `
                hidden border-transparent bg-(--poster-lime) text-[#26301a]
                md:inline-grid
            `,
        },
    },
    defaultVariants: {
        variant: 'default',
    },
})

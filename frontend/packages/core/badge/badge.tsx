import type { VariantProps } from 'class-variance-authority'

import { mergeProps } from '@base-ui/react/merge-props'
import { useRender } from '@base-ui/react/use-render'

import { cn } from '../cn'
import { badgeVariants } from './variants'

export function Badge({
    className,
    render,
    typography,
    variant = 'default',
    ...props
}: useRender.ComponentProps<'span'> & VariantProps<typeof badgeVariants>) {
    return useRender({
        defaultTagName: 'span',
        props: mergeProps<'span'>(
            {
                className: cn(badgeVariants({ className, variant, typography })),
            },
            props,
        ),
        render,
        state: {
            slot: 'badge',
            variant,
        },
    })
}

import type { ComponentProps } from 'react'

import { LoaderCircleIcon } from 'lucide-react'

import { cn } from '../cn'

export function Spinner({ className, ...props }: ComponentProps<typeof LoaderCircleIcon>) {
    return (
        <LoaderCircleIcon
            aria-hidden="true"
            data-slot="spinner"
            className={cn('size-4 shrink-0 motion-safe:animate-spin', className)}
            {...props}
        />
    )
}

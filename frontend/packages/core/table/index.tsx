import type { ComponentProps } from 'react'

import { cn } from '../cn'
import { typographyPresetVariants } from '../typography/preset-variants'

export function Table({ className, ...props }: ComponentProps<'table'>) {
    return (
        <table
            data-slot="table"
            className={cn(
                typographyPresetVariants({ preset: 'table-cell' }),
                'w-full text-start',
                className,
            )}
            {...props}
        />
    )
}

export function TableHeader({ className, ...props }: ComponentProps<'thead'>) {
    return <thead className={cn('bg-muted text-muted-foreground', className)} {...props} />
}

export function TableBody(props: ComponentProps<'tbody'>) {
    return <tbody {...props} />
}

export function TableRow({ className, ...props }: ComponentProps<'tr'>) {
    return <tr className={cn('border-b border-border', className)} {...props} />
}

export function TableHead({ className, ...props }: ComponentProps<'th'>) {
    return <th scope="col" className={cn('px-4 py-3 text-start font-bold', className)} {...props} />
}

export function TableCell({ className, ...props }: ComponentProps<'td'>) {
    return <td className={cn('px-4 py-3 align-middle', className)} {...props} />
}

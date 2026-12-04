import type { ComponentProps } from 'react'

import { cn } from '../cn'

export function Table({ className, ...props }: ComponentProps<'table'>) {
    return (
        <table
            data-slot="table"
            className={cn('w-full text-start text-sm', className)}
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
    return (
        <th
            scope="col"
            className={cn('px-4 py-3 text-start text-xs font-semibold uppercase', className)}
            {...props}
        />
    )
}

export function TableCell({ className, ...props }: ComponentProps<'td'>) {
    return <td className={cn('px-4 py-3 align-middle', className)} {...props} />
}

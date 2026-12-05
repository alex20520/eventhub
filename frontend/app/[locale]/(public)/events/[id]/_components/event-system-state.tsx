import type { ReactNode } from 'react'

import { Card } from '@repo/core/card'

export function EventSystemState({
    actions,
    children,
    code,
    title,
}: {
    actions: ReactNode
    children: ReactNode
    code: 404 | 500
    title: string
}) {
    return (
        <Card data-eventhub-system-state={code} className={`
            mx-auto my-12 grid max-w-[580px] justify-items-center gap-3 px-7 py-[52px] text-center
        `}>
            <div aria-hidden="true" className="font-display text-[100px] leading-none text-primary">
                {code}
            </div>
            <h1 className="font-display text-3xl leading-[1.18] tracking-tight">{title}</h1>
            <div className="grid max-w-[44ch] gap-2 text-muted-foreground">{children}</div>
            <div className="flex flex-wrap justify-center gap-3">{actions}</div>
        </Card>
    )
}

import type { ReactNode } from 'react'

export function ManagementScreenHeader({
    actions,
    description,
    eyebrow,
    title,
}: {
    actions: ReactNode
    description?: ReactNode
    eyebrow?: string
    title: string
}) {
    return (
        <header className={`
            flex min-w-0 flex-col items-start justify-between gap-4
            sm:flex-row
        `}>
            <div className="min-w-0">
                {eyebrow !== undefined && <p className={`
                    mb-2 flex items-center gap-2 text-2xs font-extrabold tracking-widest
                    text-muted-foreground uppercase
                    before:h-px before:w-5 before:bg-primary
                `}>{eyebrow}</p>}
                <h1 className="font-display text-3xl/tight wrap-anywhere">{title}</h1>
                {description !== undefined && (
                    <div className="mt-2 max-w-[65ch] text-sm text-muted-foreground">
                        {description}
                    </div>
                )}
            </div>
            {actions}
        </header>
    )
}

import type { ReactNode } from 'react'

import { Card } from '@repo/core/card'

export function RegistrationRecordHeader({
    action,
    back,
    identity,
    statuses,
    title,
}: {
    action?: ReactNode
    back?: ReactNode
    identity?: ReactNode
    statuses?: ReactNode
    title: string
}) {
    return (
        <header className="grid min-w-0 gap-5">
            {back}
            <div className={`
                flex min-w-0 flex-col items-start justify-between gap-5
                sm:flex-row
            `}>
                <div className="grid min-w-0 gap-1.5">
                    <h1 className="font-display text-3xl/tight">{title}</h1>
                    {identity != null ? (
                        <p className="text-sm text-muted-foreground">{identity}</p>
                    ) : null}
                </div>
                {action}
            </div>
            {statuses != null ? (
                <div className="flex flex-wrap items-start gap-x-6 gap-y-3">{statuses}</div>
            ) : null}
        </header>
    )
}

export function RegistrationRecordGrid({ children }: { children: ReactNode }) {
    return <div className={`
            grid min-w-0 items-start gap-5
            lg:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)]
        `}>{children}</div>
}

export function RegistrationRecordDetails({
    children,
    fields,
    compactFields = false,
    title,
}: {
    children?: ReactNode
    compactFields?: boolean
    fields: { key?: string; label: string; value: ReactNode }[]
    title: string
}) {
    return (
        <section aria-label={title} className="min-w-0">
            <Card className={`
                gap-5 p-5 shadow-none
                sm:p-6
            `}>
                <h2 className="font-display text-xl">{title}</h2>
                {fields.length > 0 && (
                    <dl className={compactFields ? 'grid w-full max-w-xl gap-3' : 'grid gap-3'}>
                        {fields.map(({ key, label, value }) => (
                            <div key={key ?? label} className={`
                            grid min-w-0 grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] items-baseline
                            gap-5
                        `}>
                                <dt className="text-sm text-muted-foreground">{label}</dt>
                                <dd
                                    className={
                                        compactFields
                                            ? 'min-w-0 text-sm font-bold'
                                            : 'min-w-0 text-right text-sm font-bold'
                                    }
                                >
                                    {value}
                                </dd>
                            </div>
                        ))}
                    </dl>
                )}
                {children}
            </Card>
        </section>
    )
}

export interface RegistrationRecordFact {
    dateTime: string
    description?: string
    id: string
    time: string
    title: string
}

export function RegistrationRecordHistory({
    facts,
    title,
}: {
    facts: RegistrationRecordFact[]
    title: string
}) {
    return (
        <section aria-label={title} className="min-w-0">
            <Card className={`
                gap-2 p-5 shadow-none
                sm:p-6
            `}>
                <h2 className="mb-1 font-display text-xl">{title}</h2>
                <ol>
                    {facts.map((fact) => (
                        <li key={fact.id} className={`
                            grid grid-cols-[90px_minmax(0,1fr)] gap-3 border-b border-border py-3.5
                            last:border-0
                            sm:grid-cols-[116px_minmax(0,1fr)] sm:gap-4
                        `}>
                            <time
                                dateTime={fact.dateTime}
                                className="text-xs/relaxed text-muted-foreground"
                            >
                                {fact.time}
                            </time>
                            <div className="min-w-0">
                                <strong className="text-sm">{fact.title}</strong>
                                {fact.description !== undefined ? (
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        {fact.description}
                                    </p>
                                ) : null}
                            </div>
                        </li>
                    ))}
                </ol>
            </Card>
        </section>
    )
}

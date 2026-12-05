import type { ReactNode } from 'react'

import { Card, CardContent } from '@repo/core/card'
import { cn } from '@repo/core/cn'
import { TypographyPreset, typographyPresetVariants } from '@repo/core/typography'

export function RegistrationRecordHeader({
    action,
    back,
    eyebrow,
    identity,
    statuses,
    title,
}: {
    action?: ReactNode
    back?: ReactNode
    eyebrow?: ReactNode
    identity?: ReactNode
    statuses?: ReactNode
    title: string
}) {
    return (
        <header className="grid min-w-0 gap-6 wrap-anywhere">
            {back}
            <div className={`
                flex min-w-0 flex-col items-start justify-between gap-6
                sm:flex-row
            `}>
                <div className="grid min-w-0 gap-2">
                    {eyebrow != null && (
                        <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                            <TypographyPreset as="span" preset="technical-value">
                                {eyebrow}
                            </TypographyPreset>
                        </TypographyPreset>
                    )}
                    <TypographyPreset as="h1" preset="page-title">
                        {title}
                    </TypographyPreset>
                    {identity != null ? (
                        <TypographyPreset as="p" preset="body" className="text-muted-foreground">
                            {identity}
                        </TypographyPreset>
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
        grid min-w-0 items-start gap-6
        lg:grid-cols-2
    `}>{children}</div>
}

export function RegistrationRecordDetails({
    children,
    compactFields = false,
    emphasis = 'label',
    fields,
    stackFieldsOnMobile = false,
    title,
}: {
    children?: ReactNode
    compactFields?: boolean
    emphasis?: 'label' | 'value'
    fields: { key?: string; label: string; value: ReactNode }[]
    stackFieldsOnMobile?: boolean
    title: string
}) {
    const fieldClassName = cn(`
        grid min-w-0 grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] items-baseline gap-4 wrap-anywhere
    `, stackFieldsOnMobile && `
            grid-cols-1 gap-1
            sm:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)] sm:gap-4
        `)
    const valueClassName = cn(
        typographyPresetVariants({ preset: emphasis === 'label' ? 'body' : 'label' }),
        'min-w-0',
        !compactFields && !stackFieldsOnMobile && 'text-right',
        !compactFields && stackFieldsOnMobile && `
            text-left
            sm:text-right
        `,
    )
    return (
        <section aria-label={title} className="min-w-0">
            <Card className="shadow-none">
                <CardContent className="grid">
                    <TypographyPreset as="h2" preset="section-title">
                        {title}
                    </TypographyPreset>
                    {fields.length > 0 && (
                        <dl
                            className={cn(
                                'grid gap-3',
                                compactFields && 'w-full max-w-xl',
                                stackFieldsOnMobile && `
                                    gap-4
                                    sm:gap-3
                                `,
                            )}
                        >
                            {fields.map(({ key, label, value }) => (
                                <div key={key ?? label} className={fieldClassName}>
                                    <TypographyPreset
                                        as="dt"
                                        preset={emphasis === 'label' ? 'label' : 'body'}
                                        className="text-muted-foreground"
                                    >
                                        {label}
                                    </TypographyPreset>
                                    <dd className={valueClassName}>{value}</dd>
                                </div>
                            ))}
                        </dl>
                    )}
                    {children}
                </CardContent>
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
    children,
    facts,
    title,
}: {
    children?: ReactNode
    facts: RegistrationRecordFact[]
    title: string
}) {
    return (
        <section aria-label={title} className="min-w-0">
            <Card className="shadow-none">
                <CardContent className="grid">
                    <TypographyPreset as="h2" preset="section-title">
                        {title}
                    </TypographyPreset>
                    <ol>
                        {facts.map((fact) => (
                            <li key={fact.id} className={`
                                grid grid-cols-[90px_minmax(0,1fr)] gap-3 border-b border-border
                                py-4
                                last:border-0
                                sm:grid-cols-[116px_minmax(0,1fr)] sm:gap-4
                            `}>
                                <time
                                    dateTime={fact.dateTime}
                                    className={cn(
                                        typographyPresetVariants({ preset: 'label' }),
                                        'text-muted-foreground',
                                    )}
                                >
                                    {fact.time}
                                </time>
                                <div className="min-w-0">
                                    <TypographyPreset as="span" preset="body">
                                        {fact.title}
                                    </TypographyPreset>
                                    {fact.description !== undefined ? (
                                        <TypographyPreset
                                            as="p"
                                            preset="body"
                                            className="mt-1 text-muted-foreground"
                                        >
                                            {fact.description}
                                        </TypographyPreset>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ol>
                    {children}
                </CardContent>
            </Card>
        </section>
    )
}

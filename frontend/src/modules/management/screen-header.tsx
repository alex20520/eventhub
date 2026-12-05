import type { ReactNode } from 'react'

import { TypographyPreset } from '@repo/core/typography'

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
                {eyebrow !== undefined && (
                    <TypographyPreset as="p" preset="label" className={`
                        mb-2 flex items-center gap-2 text-muted-foreground
                        before:h-px before:w-5 before:bg-primary
                    `}>
                        {eyebrow}
                    </TypographyPreset>
                )}
                <TypographyPreset as="h1" preset="page-title" className="wrap-anywhere">
                    {title}
                </TypographyPreset>
                {description !== undefined && (
                    <TypographyPreset
                        as="div"
                        preset="body"
                        className="mt-2 max-w-prose wrap-anywhere text-muted-foreground"
                    >
                        {description}
                    </TypographyPreset>
                )}
            </div>
            {actions}
        </header>
    )
}

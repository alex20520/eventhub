import type { ReactNode } from 'react'

import type { Messages } from '#/i18n/messages'

import { Card, CardContent } from '@repo/core/card'
import { TypographyPreset } from '@repo/core/typography'

export function AuthCard({ children, labels }: { children: ReactNode; labels: Messages['auth'] }) {
    return (
        <Card className="w-full max-w-[500px]">
            <CardContent className="grid">
                <TypographyPreset as="p" preset="label" className="text-primary">
                    {labels.eyebrow}
                </TypographyPreset>
                {children}
                <TypographyPreset
                    as="p"
                    preset="body"
                    className="rounded-md bg-muted p-4 text-muted-foreground"
                >
                    {labels.privacy}
                </TypographyPreset>
            </CardContent>
        </Card>
    )
}

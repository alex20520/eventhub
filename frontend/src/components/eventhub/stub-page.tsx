import Link from 'next/link'

import { buttonVariants } from '@repo/core/button'
import { Card, CardContent } from '@repo/core/card'

interface StubPageProps {
    backHref: string
    backLabel: string
    text: string
    title: string
}

export function StubPage({ backHref, backLabel, text, title }: StubPageProps) {
    return (
        <main className={`
            mx-auto max-w-(--content) px-[14px] py-16
            min-[381px]:px-[18px]
            sm:px-8
        `}>
            <Card className="mx-auto max-w-xl">
                <CardContent className="grid gap-4">
                    <h1 className="font-display text-2xl">{title}</h1>
                    <p className="text-muted-foreground">{text}</p>
                    <Link className={buttonVariants({ variant: 'outline' })} href={backHref}>
                        {backLabel}
                    </Link>
                </CardContent>
            </Card>
        </main>
    )
}

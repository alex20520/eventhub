import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import { Card } from '@repo/core/card'
import { TriangleAlertIcon } from 'lucide-react'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'

export function EventUnpublished({ locale }: { locale: Locale }) {
    const labels = getMessages(locale)
    return (
        <Card className={`
            mx-auto my-12 grid max-w-xl justify-items-center gap-6 px-7 py-12 text-center
        `}>
            <span aria-hidden="true" className={`
                grid size-16 place-items-center rounded-full bg-warning-soft text-warning
            `}>
                <TriangleAlertIcon className="size-8" />
            </span>
            <h1 className="font-display text-3xl">{labels.event.unpublished}</h1>
            <p className="max-w-[44ch] text-muted-foreground">{labels.event.unpublishedText}</p>
            <div className="flex flex-wrap justify-center gap-3">
                <Link
                    className={buttonVariants()}
                    href={localizedPath(navigation.cabinet.href, locale)}
                >
                    {labels.shell.myEvents}
                </Link>
                <Link
                    className={buttonVariants({ variant: 'outline' })}
                    href={localizedPath(navigation.catalog.href, locale)}
                >
                    {labels.shell.catalog}
                </Link>
            </div>
        </Card>
    )
}

import type { Locale, Messages } from '#/i18n/messages'

import { Button, buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
import { EventSystemState } from '@/[locale]/(public)/events/[id]/_components/event-system-state'

export default function EventError({
    cabinet,
    id,
    labels,
    locale = 'ru',
    requestId,
}: {
    cabinet: string
    id: string
    labels: Messages['error']
    locale?: Locale
    requestId: string
}) {
    return (
        <EventSystemState
            actions={
                <>
                    <form
                        action={localizedPath(`/events/${encodeURIComponent(id)}`, locale)}
                        method="get"
                    >
                        <Button typography="legacy" type="submit">
                            {labels.retry}
                        </Button>
                    </form>
                    <Link
                        className={buttonVariants({
                            className: 'hover:bg-muted',
                            typography: 'legacy',
                            variant: 'outline',
                        })}
                        href={localizedPath(navigation.cabinet.href, locale)}
                    >
                        {cabinet}
                    </Link>
                </>
            }
            code={500}
            title={labels.title}
        >
            <p>{labels.text}</p>
            <p>
                {labels.requestId}: <code>{requestId}</code>
            </p>
        </EventSystemState>
    )
}

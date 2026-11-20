import { Button, buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import type { Messages } from '#/i18n/messages'

import { EventSystemState } from './event-system-state'

export default function EventError({
    cabinet,
    id,
    labels,
    requestId,
}: {
    cabinet: string
    id: string
    labels: Messages['error']
    requestId: string
}) {
    return (
        <EventSystemState
            actions={(
                <>
                    <form action={`/events/${encodeURIComponent(id)}`} method="get">
                        <Button type="submit">{labels.retry}</Button>
                    </form>
                    <Link className={buttonVariants({ className: 'hover:bg-muted', variant: 'outline' })} href="/cabinet">
                        {cabinet}
                    </Link>
                </>
            )}
            code={500}
            title={labels.title}
        >
            <p>{labels.text}</p>
            <p>{labels.requestId}: <code>{requestId}</code></p>
        </EventSystemState>
    )
}

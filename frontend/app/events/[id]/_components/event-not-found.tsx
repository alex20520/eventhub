import Link from 'next/link'

import { buttonVariants } from '@repo/core/button'

import type { Messages } from '#/i18n/messages'

import { EventSystemState } from './event-system-state'

export default function EventNotFound({
    labels,
}: {
    labels: Messages['notFound']
}) {
    return (
        <EventSystemState
            actions={(
                <>
                    <Link className={buttonVariants({ className: 'hover:bg-primary-hover' })} href="/affiche">
                        {labels.affiche}
                    </Link>
                    <Link className={buttonVariants({ className: 'hover:bg-muted', variant: 'outline' })} href="/cabinet">
                        {labels.cabinet}
                    </Link>
                </>
            )}
            code={404}
            title={labels.title}
        >
            <p>{labels.text}</p>
        </EventSystemState>
    )
}

import type { Locale, Messages } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { localizedPath } from '#/i18n/paths'
import { EventSystemState } from '@/[locale]/(public)/events/[id]/_components/event-system-state'

export default function EventNotFound({
    labels,
    locale = 'ru',
}: {
    labels: Messages['notFound']
    locale?: Locale
}) {
    return (
        <EventSystemState
            actions={
                <>
                    <Link
                        className={buttonVariants({ className: 'hover:bg-primary-hover' })}
                        href={localizedPath('/', locale)}
                    >
                        {labels.catalog}
                    </Link>
                    <Link
                        className={buttonVariants({
                            className: 'hover:bg-muted',
                            variant: 'outline',
                        })}
                        href={localizedPath('/cabinet', locale)}
                    >
                        {labels.cabinet}
                    </Link>
                </>
            }
            code={404}
            title={labels.title}
        >
            <p>{labels.text}</p>
        </EventSystemState>
    )
}

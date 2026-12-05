import type { Locale, Messages } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { localizedPath } from '#/i18n/paths'
import { navigation } from '#/navigation/routes'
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
                        className={buttonVariants({
                            className: 'hover:bg-primary-hover',
                            typography: 'legacy',
                        })}
                        href={localizedPath(navigation.catalog.href, locale)}
                    >
                        {labels.catalog}
                    </Link>
                    <Link
                        className={buttonVariants({
                            className: 'hover:bg-muted',
                            typography: 'legacy',
                            variant: 'outline',
                        })}
                        href={localizedPath(navigation.cabinet.href, locale)}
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

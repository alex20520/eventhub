import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

export function CabinetGroupLink({ groupId, locale, className, label }: { groupId: string; locale: Locale; className?: string; label?: string }) {
    return (
        <Link
            href={localizedPath(
                `/cabinet/event-registrations/${encodeURIComponent(groupId)}`,
                locale,
            )}
            prefetch={false}
            className={className ?? buttonVariants({ variant: 'outline', className: 'justify-self-start whitespace-normal' })}
        >
            {label ?? getMessages(locale).cabinet.wholeGroup}
        </Link>
    )
}

import type { Locale } from '#/i18n/messages'

import { buttonVariants } from '@repo/core/button'
import Link from 'next/link'

import { getMessages } from '#/i18n/messages'
import { localizedPath } from '#/i18n/paths'

export function CabinetGroupLink({ groupId, locale }: { groupId: string; locale: Locale }) {
    return (
        <Link
            href={localizedPath(
                `/cabinet/registration-groups/${encodeURIComponent(groupId)}`,
                locale,
            )}
            prefetch={false}
            className={buttonVariants({
                variant: 'outline',
                className: 'justify-self-start whitespace-normal',
            })}
        >
            {getMessages(locale).cabinet.wholeGroup}
        </Link>
    )
}

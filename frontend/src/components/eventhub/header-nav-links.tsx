'use client'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'
import { useSelectedLayoutSegments } from 'next/navigation'

import { localizedPath } from '#/i18n/paths'
import { activeNavHref } from '#/navigation/routes'

interface NavLink {
    href: string
    label: string
}

export function HeaderNavLinks({
    className,
    links,
    locale,
}: {
    className: string
    links: readonly NavLink[]
    locale: Locale
}) {
    const segments = useSelectedLayoutSegments()
    const pathname = `/${segments.filter((segment) => !segment.startsWith('(')).join('/')}`
    const active = activeNavHref(pathname, links)

    return links.map(({ href, label }) => (
        <Link
            key={href}
            aria-current={href === active ? 'location' : undefined}
            className={className}
            href={localizedPath(href, locale)}
        >
            {label}
        </Link>
    ))
}

'use client'

import type { Locale } from '#/i18n/messages'

import Link from 'next/link'
import { useSelectedLayoutSegments } from 'next/navigation'

import { localizedPath } from '#/i18n/paths'

interface NavLink {
    href: string
    label: string
    relatedPaths?: readonly string[]
}

export function activeNavHref(pathname: string, links: readonly NavLink[]) {
    let activeHref: string | undefined
    let longestMatch = 0

    for (const link of links) {
        for (const path of [link.href, ...(link.relatedPaths ?? [])]) {
            if (
                path.length > longestMatch &&
                (pathname === path || pathname.startsWith(path + '/'))
            ) {
                activeHref = link.href
                longestMatch = path.length
            }
        }
    }

    return activeHref
}

export function HeaderNavLinks({
    links,
    locale,
    className,
}: {
    links: readonly NavLink[]
    locale: Locale
    className: string
}) {
    const segments = useSelectedLayoutSegments()
    const pathname = '/' + segments.filter((segment) => !segment.startsWith('(')).join('/')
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

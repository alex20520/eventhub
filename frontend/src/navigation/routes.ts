import type { Messages } from '#/i18n/messages'

export interface NavigationLink {
    href: string
    labelKey: keyof Messages['shell']
}

export const navigation = {
    catalog: { href: '/', labelKey: 'catalog' },
    cabinet: { href: '/cabinet', labelKey: 'myEvents' },
    organizer: { href: '/organizer', labelKey: 'organizer' },
    admin: { href: '/admin', labelKey: 'administration' },
    auth: { href: '/auth', labelKey: 'signIn' },
} as const satisfies Record<string, NavigationLink>

export function headerNavigation(roles: readonly string[] = []): NavigationLink[] {
    return [
        navigation.catalog,
        navigation.cabinet,
        ...(roles.includes('ROLE_ORGANIZER') ? [navigation.organizer] : []),
        ...(roles.includes('ROLE_ADMIN') ? [navigation.admin] : []),
    ]
}

export function activeNavHref(pathname: string, links: readonly Pick<NavigationLink, 'href'>[]) {
    let activeHref: string | undefined

    for (const { href } of links) {
        const matches = pathname === href || (href !== '/' && pathname.startsWith(`${href}/`))

        if (matches && href.length > (activeHref?.length ?? 0)) {
            activeHref = href
        }
    }

    return activeHref
}

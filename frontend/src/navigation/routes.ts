import type { Messages } from '#/i18n/messages'

interface NavigationLink {
    href: string
    labelKey: keyof Messages['shell']
}

export const navigation = {
    catalog: { href: '/', labelKey: 'catalog' },
    cabinet: { href: '/cabinet', labelKey: 'myEvents' },
    auth: { href: '/auth', labelKey: 'signIn' },
} as const satisfies Record<string, NavigationLink>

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

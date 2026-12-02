import type { Messages } from '#/i18n/messages'

interface NavigationLink {
    href: string
    labelKey: keyof Messages['shell']
    relatedPaths?: readonly string[]
}

export const navigation = {
    catalog: { href: '/', labelKey: 'catalog', relatedPaths: ['/events'] },
    cabinet: { href: '/cabinet', labelKey: 'myEvents' },
    auth: { href: '/auth', labelKey: 'signIn' },
} as const satisfies Record<string, NavigationLink>

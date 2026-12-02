import { expect, it } from 'vitest'

import { activeNavHref } from './header-nav-links'

const links = [
    { href: '/', label: 'Афиша', relatedPaths: ['/events'] },
    { href: '/cabinet', label: 'Мои события' },
    { href: '/cabinet/settings', label: 'Настройки' },
]

it.each([
    ['/', '/'],
    ['/events/123', '/'],
    ['/cabinet/registrations/123', '/cabinet'],
    ['/cabinet/settings/profile', '/cabinet/settings'],
    ['/cabinet-other', undefined],
    ['/auth', undefined],
] as const)('выбирает раздел для %s', (pathname, expected) => {
    expect(activeNavHref(pathname, links)).toBe(expected)
})

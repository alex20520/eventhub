import { expect, it } from 'vitest'

import { activeNavHref, navigation } from '#/navigation/routes'

const links = [
    navigation.catalog,
    navigation.cabinet,
    { href: '/cabinet/settings', label: 'Настройки' },
]

it.each([
    ['/', '/'],
    ['/events/123', undefined],
    ['/cabinet/event-registrations/123', '/cabinet'],
    ['/cabinet/settings/profile', '/cabinet/settings'],
    ['/cabinet-other', undefined],
    ['/auth', undefined],
] as const)('выбирает раздел для %s', (pathname, expected) => {
    expect(activeNavHref(pathname, links)).toBe(expected)
})

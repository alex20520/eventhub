import { expect, it } from 'vitest'

import { activeNavHref, headerNavigation, navigation } from '#/navigation/routes'

const links = [
    navigation.catalog,
    navigation.cabinet,
    { href: '/cabinet/settings', label: 'Настройки' },
    navigation.organizer,
    navigation.admin,
]

it.each([
    ['/', '/'],
    ['/events/123', undefined],
    ['/cabinet/event-registrations/123', '/cabinet'],
    ['/cabinet/settings/profile', '/cabinet/settings'],
    ['/cabinet-other', undefined],
    ['/auth', undefined],
    ['/organizer/events/123/participants', '/organizer'],
    ['/admin/registrations/123', '/admin'],
    ['/admin-other', undefined],
] as const)('выбирает раздел для %s', (pathname, expected) => {
    expect(activeNavHref(pathname, links)).toBe(expected)
})

it.each([
    [[], ['/', '/cabinet']],
    [['ROLE_PARTICIPANT'], ['/', '/cabinet']],
    [['ROLE_ORGANIZER'], ['/', '/cabinet', '/organizer']],
    [['ROLE_ADMIN'], ['/', '/cabinet', '/admin']],
    [
        ['ROLE_ADMIN', 'ROLE_ORGANIZER'],
        ['/', '/cabinet', '/organizer', '/admin'],
    ],
    [['ROLE_ADMINISTRATOR'], ['/', '/cabinet']],
])('добавляет только доступные роли %j после основных пунктов', (roles, expected) => {
    expect(headerNavigation(roles).map(({ href }) => href)).toStrictEqual(expected)
})

import { describe, expect, it, vi } from 'vitest'

import { authReturnPath } from '#/modules/participant-session/auth-return'

vi.mock('server-only', () => ({}))

describe('безопасный возврат в кабинет', () => {
    it.each([
        [
            '/ru/management/events/event-42/occupancy-summary',
            '/ru/management/events/event-42/occupancy-summary',
        ],
        [
            '/management/events/event-42/occupancy-summary',
            '/en/management/events/event-42/occupancy-summary',
        ],
        ['/ru/organizer?page=2', '/ru/organizer?page=2'],
        [
            '/admin/events/23/participants?status=all&page=2',
            '/en/admin/events/23/participants?status=all&page=2',
        ],
        [
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?listPage=2&status=expired',
            '/en/admin/registrations/019b1000-0000-7000-8000-000000000003?listPage=2&status=expired',
        ],
        [
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?page=2&listPage=3&status=expired',
            '/en/admin/registrations/019b1000-0000-7000-8000-000000000003?page=2&listPage=3&status=expired',
        ],
        ['/admin', '/en/admin'],
        ['/cabinet', '/en/cabinet'],
        ['/ru/cabinet', '/ru/cabinet'],
        ['/en/cabinet?period=past&page=2', '/en/cabinet?period=past&page=2'],
        ['/cabinet?page=2147483647', '/en/cabinet?page=2147483647'],
        ['/cabinet/event-registrations/group-42', '/en/cabinet/event-registrations/group-42'],
        [
            '/en/cabinet/event-registrations/group-42?paymentReturn=1',
            '/en/cabinet/event-registrations/group-42?paymentReturn=1',
        ],
        ['/ru/events/event-42/registration', '/ru/events/event-42/registration'],
        ['/en/event-registrations/group-42/checkout', '/en/event-registrations/group-42/checkout'],
        ['/en/event-registrations/group-42/result', '/en/event-registrations/group-42/result'],
    ])('сохраняет разрешённый путь %s', (input, expected) => {
        expect(authReturnPath(input, 'en')).toBe(expected)
    })

    it.each(
        [
            undefined,
            '/management/events/event-42/occupancy-summary?employee=true',
            '/management/events/event-42/occupancy-summary?email=private@example.test',
            '/management/events/%2f/occupancy-summary',
            '/management/events/%252f/occupancy-summary',
            '/management/events/%2e%2e/occupancy-summary',
            '/management/events/a%40b/occupancy-summary',
            '/management/events/%/occupancy-summary',
            '/management/events/event-42/occupancy-summary/extra',
            '/management/events//occupancy-summary',
            '/admin/events/%2f/participants',
            '/admin/events/23/participants?status[]=confirmed',
            '/admin/events/23/participants?page=0',
            '/admin?page=1&page=2',
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?listPage=0',
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?page=0',
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?page=2147483648',
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?page=2&page=3',
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?page=2&email=private@example.test',
            '/admin/registrations/019b1000-0000-7000-8000-000000000003?email=private@example.test',
            '/organizer/registrations/019b1000-0000-7000-8000-000000000003',
            '/organizer?role=admin',
            '/ru/cabinet/registration-groups/group-42',
            '/en/applications/group-42/result',
            '/en/registration-groups/group-42/checkout',
            ['/en/cabinet', '/ru/cabinet'],
            'https://evil.example/cabinet',
            '//evil.example/cabinet',
            String.raw`/en/cabinet\evil`,
            '/en/cabinet#token=secret',
            '/en/cabinet?email=person@example.test',
            '/en/cabinet?period=all',
            '/en/cabinet?period=current&period=past',
            '/en/cabinet?page=1&page=2',
            '/en/cabinet?page=0',
            '/en/cabinet?page=2147483648',
            '/en/cabinet?page=1e2',
            '/en/cabinet?page=',
            '/en/cabinet?period=past?token=secret',
            '/en/cabinet/admin',
            '/en/cabinet/registrations/seat-42',
            '/en/cabinet/event-registrations/group-42?paymentReturn=0',
            '/en/cabinet/event-registrations/group-42?paymentReturn=1&paymentReturn=1',
            '/en/cabinet/registrations/seat?token=secret',
            '/en/cabinet/registrations/%2e%2e',
            '/en/cabinet/registrations/one%2ftwo',
            '/en/cabinet/registrations/one%5ctwo',
            '/en/cabinet/registrations/%252f%252fevil.example',
            '/en/cabinet/event-registrations/a%3fb',
            '/en/cabinet/event-registrations/a%00b',
            '/en/cabinet/event-registrations/a%40b',
            '/en/cabinet/event-registrations/%',
            '/en/events/seat/registration?success=true',
        ].map((input) => ({ input })),
    )('возвращает на главную для $input', ({ input }) => {
        expect(authReturnPath(input, 'en')).toBe('/en')
    })
})

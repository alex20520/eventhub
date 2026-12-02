import { describe, expect, it, vi } from 'vitest'

import { authReturnPath } from '#/modules/participant-session/auth-return'

vi.mock('server-only', () => ({}))

describe('безопасный возврат в кабинет', () => {
    it.each([
        ['/cabinet', '/en/cabinet'],
        ['/ru/cabinet', '/ru/cabinet'],
        ['/en/cabinet?period=past&page=2', '/en/cabinet?period=past&page=2'],
        ['/cabinet?page=2147483647', '/en/cabinet?page=2147483647'],
        ['/cabinet/registrations/seat-42', '/en/cabinet/registrations/seat-42'],
        ['/ru/cabinet/registration-groups/group-42', '/ru/cabinet/registration-groups/group-42'],
        ['/ru/events/event-42/registration', '/ru/events/event-42/registration'],
        ['/en/registration-groups/group-42/checkout', '/en/registration-groups/group-42/checkout'],
        ['/en/registration-groups/group-42/result', '/en/registration-groups/group-42/result'],
    ])('сохраняет разрешённый путь %s', (input, expected) => {
        expect(authReturnPath(input, 'en')).toBe(expected)
    })

    it.each(
        [
            undefined,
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
            '/en/cabinet/registrations/seat?token=secret',
            '/en/cabinet/registrations/%2e%2e',
            '/en/cabinet/registrations/one%2ftwo',
            '/en/cabinet/registrations/one%5ctwo',
            '/en/cabinet/registrations/%252f%252fevil.example',
            '/en/cabinet/registration-groups/a%3fb',
            '/en/cabinet/registration-groups/a%00b',
            '/en/cabinet/registration-groups/a%40b',
            '/en/cabinet/registration-groups/%',
            '/en/events/seat/registration?success=true',
        ].map((input) => ({ input })),
    )('возвращает на главную для $input', ({ input }) => {
        expect(authReturnPath(input, 'en')).toBe('/en')
    })
})

import type { Locale } from '#/i18n/messages'

import { renderToReadableStream } from 'react-dom/server'
import { describe, expect, it, vi } from 'vitest'

import { getLocale } from '#/i18n/locale'
import AuthPage from '@/[locale]/(public)/auth/page'

vi.mock('server-only', () => ({}))
vi.mock('#/i18n/locale', () => ({ getLocale: vi.fn() }))
vi.mock('#/components/eventhub/site-header', () => ({ SiteHeader: () => null }))
vi.mock('#/components/eventhub/site-footer', () => ({ SiteFooter: () => null }))
vi.mock('#/modules/participant-session/participant-session-boundary', () => ({
    ParticipantSessionBoundary: ({ returnPath }: { returnPath: string }) => (
        <div data-return-path={returnPath} />
    ),
}))

async function renderReturnPath(locale: Locale, target?: string | string[]) {
    vi.mocked(getLocale).mockResolvedValue(locale)
    const stream = await renderToReadableStream(
        <AuthPage searchParams={Promise.resolve({ returnTo: target })} />,
    )
    await stream.allReady
    const html = await new Response(stream).text()
    return /data-return-path="([^"]+)"/.exec(html)?.[1]
}

describe.each<Locale>(['ru', 'en'])('серверная цель продолжения входа: %s', (locale) => {
    it.each([
        '/events/event-42/registration',
        '/registration-groups/7ad4604a-0d82-4b27-bdb0-d5a0f72bc4fc/checkout',
        '/registration-groups/7ad4604a-0d82-4b27-bdb0-d5a0f72bc4fc/result',
    ])('сохраняет ресурс и локаль для %s', async (path) => {
        await expect(renderReturnPath(locale, `/${locale}${path}`)).resolves.toBe(
            `/${locale}${path}`,
        )
        await expect(renderReturnPath(locale, path)).resolves.toBe(`/${locale}${path}`)
    })

    it.each(
        [
            undefined,
            '',
            'https://evil.example/en/events/event-42/registration',
            'http://localhost/en/events/event-42/registration',
            '//evil.example/en/events/event-42/registration',
            '///events/event-42/registration',
            'javascript:alert(1)',
            '/cabinet',
            '/events/event-42',
            '/auth',
            '/de/events/event-42/registration',
            '/ru/en/events/event-42/registration',
            '/registration-groups/group-42/payments',
            '/events//registration',
            '/events/../registration',
            '/events/./registration',
            '/events/%2e%2e/registration',
            '/events/%252e%252e/registration',
            '/events/one%2ftwo/registration',
            '/events/one%5ctwo/registration',
            '/events/one%3ftwo/registration',
            '/events/one%23two/registration',
            '/events/%00/registration',
            '/events/%0a/registration',
            '/events/%/registration',
            '/events/%E0%A4%A/registration',
            '/events/event-42/registration/',
            '/%65vents/event-42/registration',
            '%2fen%2fevents%2fevent-42%2fregistration',
            String.raw`/\evil.example/events/event-42/registration`,
            ' /events/event-42/registration',
            '/events/participant@example.com/registration',
            '/events/event-42/registration?email=participant@example.com&code=012345',
            '/registration-groups/group-42/result?success=true&token=private-token',
            '/registration-groups/group-42/result#participant-name',
            ['/events/event-42/registration', '/registration-groups/group-42/result'],
        ].map((target) => ({ target })),
    )('использует афишу для недопустимой цели $target', async ({ target }) => {
        await expect(renderReturnPath(locale, target)).resolves.toBe(`/${locale}`)
    })
})

it('сохраняет явно указанную исходную локаль даже при другой настройке страницы входа', async () => {
    await expect(renderReturnPath('ru', '/en/events/event-42/registration')).resolves.toBe(
        '/en/events/event-42/registration',
    )
    await expect(renderReturnPath('en', '/ru/registration-groups/group-42/result')).resolves.toBe(
        '/ru/registration-groups/group-42/result',
    )
})

it('разрешает локализованную главную и отклоняет дополнительные параметры', async () => {
    await expect(renderReturnPath('ru', '/en')).resolves.toBe('/en')
    await expect(renderReturnPath('en', '/ru?token=secret')).resolves.toBe('/en')
})

it('кодирует только идентификатор, не интерпретируя его как дополнительный маршрут', async () => {
    await expect(renderReturnPath('en', '/en/events/event%3A42/registration')).resolves.toBe(
        '/en/events/event%3A42/registration',
    )
})

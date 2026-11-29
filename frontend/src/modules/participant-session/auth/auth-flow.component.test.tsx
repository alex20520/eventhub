import type { Locale } from '#/i18n/messages'

import { expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'

import { getMessages } from '#/i18n/messages'
import { AuthFlow } from '#/modules/participant-session/auth/auth-flow'
import { nextNavigationMock, nextRouterMock } from '#/tests/mocks/next-navigation'

it.each<Locale>(['ru', 'en'])(
    'продолжает A02 по серверной цели на %s только после подтверждения и без бизнес-операций',
    async (locale) => {
        const labels = getMessages(locale).auth
        const target = `/${locale}/registration-groups/group-42/result`
        nextNavigationMock.searchParams.set('returnTo', '//evil.example')
        nextNavigationMock.searchParams.set('success', 'true')
        const request = vi.mocked(fetch)
        request.mockResolvedValueOnce(new Response(null, { status: 202 }))
        request.mockResolvedValueOnce(new Response(null, { status: 401 }))
        request.mockResolvedValueOnce(Response.json({ authenticated: true }, { status: 201 }))
        const screen = await render(<AuthFlow labels={labels} returnPath={target} />)

        expect(nextRouterMock.replace).not.toHaveBeenCalled()
        await screen.getByRole('textbox', { name: labels.email }).fill('participant@example.com')
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.accepted)
        expect(nextRouterMock.replace).not.toHaveBeenCalled()

        await screen.getByRole('textbox', { name: labels.code }).fill('012345')
        await screen.getByRole('button', { name: labels.verifyCode }).click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.verificationError)
        expect(nextRouterMock.replace).not.toHaveBeenCalled()

        await screen.getByRole('button', { name: labels.verifyCode }).click()
        await expect
            .poll(() => vi.mocked(nextRouterMock.replace).mock.calls)
            .toStrictEqual([[target]])
        expect(request.mock.calls.map(([url]) => url)).toStrictEqual([
            '/api/participant/email-codes',
            '/api/participant/sessions',
            '/api/participant/sessions',
        ])
        expect(target).not.toMatch(/participant|012345|email|token|success|[?#]/)
        expect(nextRouterMock.push).not.toHaveBeenCalled()
    },
)

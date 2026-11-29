import type { Locale } from '#/i18n/messages'

import { zCreateSessionBody } from '@repo/api/schemas'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { AuthCode } from '#/modules/participant-session/auth/auth-code'
import { AuthFlow } from '#/modules/participant-session/auth/auth-flow'

const emailAddress = 'participant@example.com'

afterEach(() => {
    vi.unstubAllGlobals()
})

function mockRequest() {
    const request = vi.fn<typeof fetch>()
    vi.stubGlobal('fetch', request)
    return request
}

async function renderCode(locale: Locale = 'en') {
    const labels = getMessages(locale).auth
    const onVerified = vi.fn()
    const onChangeEmail = vi.fn()
    const screen = await render(
        <AuthCode
            labels={labels}
            step={{ email: emailAddress, accepted: true }}
            onChangeEmail={onChangeEmail}
            onVerified={onVerified}
        />,
    )
    return {
        screen,
        labels,
        onVerified,
        onChangeEmail,
        code: screen.getByRole('textbox', { name: labels.code }),
        verify: screen.getByRole('button', { name: labels.verifyCode }),
        resend: screen.getByRole('button', { name: labels.resendCode }),
        changeEmail: screen.getByRole('button', { name: labels.changeEmail }),
    }
}

it.each<Locale>(['ru', 'en'])(
    'валидирует ровно шесть цифр и связывает ошибки с полем на %s',
    async (locale) => {
        const request = mockRequest()
        const { code, labels, onVerified, screen, verify } = await renderCode(locale)

        await verify.click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.codeRequired)
        await expect
            .element(code)
            .toHaveAccessibleDescription(`${labels.codeHint} ${labels.codeRequired}`)
        await expect.element(code).toHaveAttribute('aria-invalid', 'true')
        await expect.element(code).toHaveAttribute('autocomplete', 'one-time-code')
        await expect.element(code).toHaveAttribute('inputmode', 'numeric')

        for (const invalid of ['1', '12345', '1234567', '12345a', '１２３４５６', '123 56']) {
            expect(zCreateSessionBody.shape.code.safeParse(invalid).success).toBe(false)
            await code.fill(invalid)
            await verify.click()
            await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.codeInvalid)
            await expect
                .element(code)
                .toHaveAccessibleDescription(`${labels.codeHint} ${labels.codeInvalid}`)
            await expect.element(code).toHaveValue(invalid)
        }

        expect(request).not.toHaveBeenCalled()
        expect(onVerified).not.toHaveBeenCalled()
    },
)

it.each<Locale>(['ru', 'en'])(
    'отправляет email и код с ведущим нулём и продолжает только после ответа сессии на %s',
    async (locale) => {
        const request = mockRequest()
        const pending = Promise.withResolvers<Response>()
        request.mockReturnValue(pending.promise)
        const { changeEmail, code, labels, onVerified, resend, screen, verify } =
            await renderCode(locale)

        await code.fill('012345')
        expect(request).not.toHaveBeenCalled()
        await verify.click()
        await expect.element(screen.getByRole('button', { name: labels.verifying })).toBeDisabled()
        await expect.element(code).toHaveAttribute('readonly')
        await expect.element(resend).toBeDisabled()
        await expect.element(changeEmail).toBeDisabled()
        expect(onVerified).not.toHaveBeenCalled()

        code.element().focus()
        await userEvent.keyboard('{Enter}{Enter}')
        const element = code.element()

        if (!(element instanceof HTMLInputElement)) {
            throw new TypeError('Expected a code input')
        }

        element.form?.requestSubmit()
        expect(request).toHaveBeenCalledExactlyOnceWith('/api/participant/sessions', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ email: emailAddress, code: '012345' }),
            cache: 'no-store',
        })

        pending.resolve(
            Response.json(
                { authenticated: true, expiresAt: '2099-01-01T00:00:00Z' },
                { status: 201 },
            ),
        )
        await expect.poll(() => onVerified.mock.calls).toStrictEqual([[]])
        expect(request).toHaveBeenCalledTimes(1)
        expect(globalThis.location.href).not.toContain(emailAddress)
        expect(globalThis.location.href).not.toContain('012345')
    },
)

it.each([
    { locale: 'ru', reason: 'wrong' },
    { locale: 'en', reason: 'expired' },
    { locale: 'ru', reason: 'replaced' },
    { locale: 'en', reason: 'consumed' },
] as const)(
    'обрабатывает $reason как безопасную ошибку Identity на $locale и позволяет исправить код',
    async ({ locale }) => {
        // The public Identity contract deliberately uses the same invalid_code
        // response for all these causes; no invented error discriminator.
        const request = mockRequest()
        request.mockResolvedValue(
            Response.json({ error: { code: 'invalid_code', message: 'PRIVATE' } }, { status: 401 }),
        )
        const { code, labels, onVerified, screen, verify } = await renderCode(locale)

        await code.fill('123456')
        await verify.click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.verificationError)
        await expect
            .element(code)
            .toHaveAccessibleDescription(`${labels.codeHint} ${labels.verificationError}`)
        await expect.element(code).toHaveFocus()
        await expect.element(code).toHaveValue('123456')
        await expect.element(screen.getByText(emailAddress, { exact: true })).toBeVisible()
        await expect.element(screen.getByRole('alert')).not.toHaveTextContent('PRIVATE')
        expect(onVerified).not.toHaveBeenCalled()
        expect(request).toHaveBeenCalledTimes(1)

        request.mockResolvedValue(Response.json({ authenticated: true }, { status: 201 }))
        await code.fill('654321')
        await expect.element(code).toHaveAttribute('aria-invalid', 'false')
        await verify.click()
        await expect.poll(() => onVerified.mock.calls).toStrictEqual([[]])
        expect(request).toHaveBeenCalledTimes(2)
    },
)

it.each([200, 202, 204, 403, 422, 429, 500, 502])(
    'не подтверждает вход по HTTP %s и не показывает персональное тело ответа',
    async (status) => {
        const request = mockRequest()
        request.mockResolvedValue(
            new Response(status === 204 ? null : 'PRIVATE email code token', { status }),
        )
        const { code, labels, onVerified, screen, verify } = await renderCode()

        await code.fill('123456')
        await verify.click()
        await expect
            .element(screen.getByRole('alert'))
            .toHaveTextContent(
                status === 422 ? labels.verificationError : labels.verificationUnavailable,
            )
        await expect.element(code).toHaveValue('123456')
        await expect.element(screen.getByRole('alert')).not.toHaveTextContent('PRIVATE')
        expect(onVerified).not.toHaveBeenCalled()
        expect(request).toHaveBeenCalledTimes(1)
    },
)

it.each(['', '{', '{}', '{"authenticated":false}', '{"authenticated":"true"}'])(
    'не подтверждает вход по некорректному ответу 201: %s',
    async (body) => {
        const request = mockRequest()
        request.mockResolvedValue(new Response(body, { status: 201 }))
        const { code, labels, onVerified, screen, verify } = await renderCode()
        await code.fill('123456')
        await verify.click()
        await expect
            .element(screen.getByRole('alert'))
            .toHaveTextContent(labels.verificationUnavailable)
        expect(onVerified).not.toHaveBeenCalled()
    },
)

it('при потере ответа проверки сохраняет ввод без входа и допускает явную попытку', async () => {
    const request = mockRequest()
    request.mockRejectedValue(new TypeError('PRIVATE network diagnostics'))
    const { code, labels, onVerified, screen, verify } = await renderCode()
    await code.fill('123456')
    await verify.click()
    await expect
        .element(screen.getByRole('alert'))
        .toHaveTextContent(labels.verificationUnavailable)
    await expect.element(code).toHaveValue('123456')
    expect(onVerified).not.toHaveBeenCalled()
    await userEvent.tab()
    await expect
        .element(screen.getByRole('alert'))
        .toHaveTextContent(labels.verificationUnavailable)

    request.mockResolvedValue(Response.json({ authenticated: true }, { status: 201 }))
    await verify.click()
    await expect.poll(() => onVerified.mock.calls).toStrictEqual([[]])
    expect(request).toHaveBeenCalledTimes(2)
})

it('повторно запрашивает код только явно и блокирует все независимые запросы во время ожидания', async () => {
    const request = mockRequest()
    const pending = Promise.withResolvers<Response>()
    request.mockReturnValue(pending.promise)
    const { changeEmail, code, labels, onChangeEmail, onVerified, resend, screen, verify } =
        await renderCode()
    await code.fill('123456')
    await resend.click()
    await expect.element(screen.getByRole('button', { name: labels.resending })).toBeDisabled()
    await expect.element(verify).toBeDisabled()
    await expect.element(changeEmail).toBeDisabled()
    await expect.element(code).toHaveAttribute('readonly')

    code.element().focus()
    await userEvent.keyboard('{Enter}{Enter}')
    const element = code.element()

    if (!(element instanceof HTMLInputElement)) {
        throw new TypeError('Expected a code input')
    }

    element.form?.requestSubmit()

    // Native disabled controls also reject synthetic attempts to resend/change.
    for (const button of [screen.getByRole('button', { name: labels.resending }), changeEmail]) {
        const control = button.element()

        if (!(control instanceof HTMLButtonElement)) {
            throw new TypeError('Expected a button')
        }

        control.click()
    }

    expect(onChangeEmail).not.toHaveBeenCalled()
    expect(onVerified).not.toHaveBeenCalled()
    expect(request).toHaveBeenCalledExactlyOnceWith('/api/participant/email-codes', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email: emailAddress }),
        cache: 'no-store',
    })

    pending.resolve(new Response(null, { status: 202 }))
    await expect.element(screen.getByRole('status')).toHaveTextContent(labels.accepted)
    await expect.element(code).toHaveValue('')
    await expect.element(code).toHaveFocus()
    await expect.element(resend).toBeEnabled()
    expect(request).toHaveBeenCalledTimes(1)
    expect(onVerified).not.toHaveBeenCalled()
})

it.each<Locale>(['ru', 'en'])(
    'сбрасывает старый код и связанную ошибку после принятия нового запроса на %s',
    async (locale) => {
        const request = mockRequest()
        request.mockResolvedValueOnce(new Response(null, { status: 401 }))
        request.mockResolvedValueOnce(new Response(null, { status: 202 }))
        const { code, labels, onVerified, resend, screen, verify } = await renderCode(locale)
        await code.fill('123456')
        await verify.click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.verificationError)
        await resend.click()
        await expect.element(code).toHaveValue('')
        await expect.element(code).toHaveAttribute('aria-invalid', 'false')
        await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.accepted)
        expect(onVerified).not.toHaveBeenCalled()
        expect(request).toHaveBeenCalledTimes(2)
    },
)

it.each([null, '45', 'PRIVATE untrusted value'])(
    'объясняет лимит повторной отправки Retry-After=%s без автоматических запросов',
    async (retryAfter) => {
        const request = mockRequest()
        request.mockResolvedValue(
            new Response('PRIVATE', {
                status: 429,
                headers: retryAfter === null ? {} : { 'Retry-After': retryAfter },
            }),
        )
        const { code, labels, onVerified, resend, screen } = await renderCode()
        await code.fill('123456')
        await resend.click()
        await expect.element(screen.getByText(labels.rateLimited, { exact: true })).toBeVisible()
        await expect
            .element(
                screen.getByText(
                    retryAfter === '45'
                        ? labels.retryAfter.replace('{seconds}', '45')
                        : labels.rateLimited,
                    { exact: true },
                ),
            )
            .toBeVisible()
        await expect.element(screen.getByRole('alert')).not.toHaveTextContent('PRIVATE')
        await expect.element(code).toHaveValue('123456')
        await expect.element(resend).toBeEnabled()
        expect(onVerified).not.toHaveBeenCalled()
        expect(request).toHaveBeenCalledTimes(1)

        request.mockResolvedValue(new Response(null, { status: 202 }))
        await resend.click()
        await expect.element(code).toHaveValue('')
        expect(request).toHaveBeenCalledTimes(2)
    },
)

it.each(['network', 'unexpected'])(
    'сохраняет возможность ввести полученный код при неизвестном исходе повторной отправки: %s',
    async (failure) => {
        const request = mockRequest()

        if (failure === 'network') {
            request.mockRejectedValue(new TypeError('PRIVATE'))
        } else {
            request.mockResolvedValue(new Response('PRIVATE', { status: 500 }))
        }

        const { code, labels, onVerified, resend, screen, verify } = await renderCode()
        await code.fill('123456')
        await resend.click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.networkError)
        await expect.element(code).toHaveValue('123456')
        await expect.element(verify).toBeEnabled()
        expect(onVerified).not.toHaveBeenCalled()
        expect(request).toHaveBeenCalledTimes(1)

        request.mockResolvedValue(Response.json({ authenticated: true }, { status: 201 }))
        await verify.click()
        await expect.poll(() => onVerified.mock.calls).toStrictEqual([[]])
    },
)

it.each<Locale>(['ru', 'en'])(
    'возвращает к email с фокусом, сбрасывает код и проверяет только новый адрес на %s',
    async (locale) => {
        const labels = getMessages(locale).auth
        const request = mockRequest()
        request.mockResolvedValueOnce(new Response(null, { status: 202 }))
        request.mockResolvedValueOnce(new Response(null, { status: 401 }))
        request.mockResolvedValueOnce(new Response(null, { status: 202 }))
        request.mockResolvedValueOnce(Response.json({ authenticated: true }, { status: 201 }))
        const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)
        const email = screen.getByRole('textbox', { name: labels.email })
        const code = screen.getByRole('textbox', { name: labels.code })
        await email.fill(emailAddress)
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await code.fill('123456')
        await screen.getByRole('button', { name: labels.verifyCode }).click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.verificationError)

        await screen.getByRole('button', { name: labels.changeEmail }).click()
        await expect.element(email).toHaveValue(emailAddress)
        await expect.element(email).toHaveFocus()
        await expect.element(screen.getByRole('alert')).not.toBeInTheDocument()
        expect(request).toHaveBeenCalledTimes(2)
        await email.fill('new@example.com')
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await expect.element(code).toHaveValue('')
        await expect.element(code).toHaveAttribute('aria-invalid', 'false')
        await expect.element(screen.getByText('new@example.com', { exact: true })).toBeVisible()
        await code.fill('654321')
        await screen.getByRole('button', { name: labels.verifyCode }).click()
        await expect
            .element(screen.getByRole('heading', { name: labels.signedInTitle }))
            .toBeVisible()
        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.signedIn)
        expect(
            request.mock.calls.map(([url, init]) => [
                url,
                JSON.parse(typeof init?.body === 'string' ? init.body : ''),
            ]),
        ).toStrictEqual([
            ['/api/participant/email-codes', { email: emailAddress }],
            ['/api/participant/sessions', { email: emailAddress, code: '123456' }],
            ['/api/participant/email-codes', { email: 'new@example.com' }],
            ['/api/participant/sessions', { email: 'new@example.com', code: '654321' }],
        ])
    },
)

it.each<Locale>(['ru', 'en'])(
    'проходит A01–A02 клавиатурой на %s, сохраняет порядок и не отправляет операцию после входа',
    async (locale) => {
        const labels = getMessages(locale).auth
        const request = mockRequest()
        request.mockResolvedValueOnce(new Response(null, { status: 202 }))
        request.mockResolvedValueOnce(Response.json({ authenticated: true }, { status: 201 }))
        const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)
        const email = screen.getByRole('textbox', { name: labels.email })
        await email.fill(emailAddress)
        email.element().focus()
        await userEvent.keyboard('{Tab}{Enter}')
        await expect.element(screen.getByRole('heading', { name: labels.codeTitle })).toHaveFocus()
        await userEvent.tab()
        const code = screen.getByRole('textbox', { name: labels.code })
        await expect.element(code).toHaveFocus()
        await userEvent.keyboard('012345')
        await expect.element(code).toHaveFocus()
        expect(request).toHaveBeenCalledTimes(1)
        await userEvent.tab()
        await expect.element(screen.getByRole('button', { name: labels.verifyCode })).toHaveFocus()
        await userEvent.tab()
        await expect.element(screen.getByRole('button', { name: labels.resendCode })).toHaveFocus()
        await userEvent.tab()
        await expect.element(screen.getByRole('button', { name: labels.changeEmail })).toHaveFocus()
        await userEvent.keyboard('{Shift>}{Tab}{Tab}{/Shift}{Enter}')
        await expect
            .element(screen.getByRole('heading', { name: labels.signedInTitle }))
            .toHaveFocus()
        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.signedIn)
        await userEvent.keyboard('{Enter}')
        expect(request).toHaveBeenCalledTimes(2)
    },
)

it('сохраняет доступность кода и действий на узком экране', async () => {
    await page.viewport(320, 700)

    try {
        const { changeEmail, code, resend, verify } = await renderCode()

        for (const control of [code, verify, resend, changeEmail]) {
            await expect.element(control).toBeVisible()
        }

        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(globalThis.innerWidth)
    } finally {
        await page.viewport(1280, 720)
    }
})

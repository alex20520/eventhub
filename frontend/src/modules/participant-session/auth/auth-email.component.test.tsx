import type { Locale } from '#/i18n/messages'

import { zRequestEmailCodeBody } from '@repo/api/schemas'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { AuthEmail } from '#/modules/participant-session/auth/auth-email'
import { AuthFlow } from '#/modules/participant-session/auth/auth-flow'

afterEach(() => {
    vi.unstubAllGlobals()
})

function mockRequest() {
    const request = vi.fn<typeof fetch>()
    vi.stubGlobal('fetch', request)
    return request
}

it.each<Locale>(['ru', 'en'])(
    'показывает связанные с email ошибки на %s до запроса',
    async (locale) => {
        const labels = getMessages(locale).auth
        const request = mockRequest()
        const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)
        const email = screen.getByRole('textbox', { name: labels.email })
        const submit = screen.getByRole('button', { name: labels.sendCode })

        await submit.click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.emailRequired)
        await expect.element(email).toHaveAccessibleDescription(labels.emailRequired)
        await expect.element(email).toHaveAttribute('aria-invalid', 'true')

        await email.fill('invalid-address')
        await submit.click()
        await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.emailInvalid)
        await expect.element(email).toHaveAccessibleDescription(labels.emailInvalid)
        expect(request).not.toHaveBeenCalled()
    },
)

it('использует ограничения generated Identity-схемы и сохраняет некорректный ввод', async () => {
    const labels = getMessages('en').auth
    const request = mockRequest()
    const onContinue = vi.fn()
    const screen = await render(<AuthEmail labels={labels} onContinue={onContinue} />)
    const email = screen.getByRole('textbox', { name: labels.email })
    const addresses = [
        ' ',
        'user@example',
        'user..name@example.com',
        ' user@example.com ',
        `${'a'.repeat(243)}@example.com`,
    ]

    for (const address of addresses) {
        expect(zRequestEmailCodeBody.safeParse({ email: address }).success).toBe(false)
        await email.fill(address)
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await expect.element(screen.getByRole('alert')).toBeVisible()
        await expect.element(email).toHaveValue(address)
    }

    expect(request).not.toHaveBeenCalled()
    expect(onContinue).not.toHaveBeenCalled()
})

it('блокирует независимые отправки и изменение email во время ожидания', async () => {
    const labels = getMessages('en').auth
    const request = mockRequest()
    const pending = Promise.withResolvers<Response>()
    request.mockReturnValue(pending.promise)
    const onContinue = vi.fn()
    const screen = await render(<AuthEmail labels={labels} onContinue={onContinue} />)
    const email = screen.getByRole('textbox', { name: labels.email })

    await email.fill('participant@example.com')
    await screen.getByRole('button', { name: labels.sendCode }).click()
    const waiting = screen.getByRole('button', { name: labels.submitting })
    await expect.element(waiting).toBeDisabled()
    await expect.element(waiting).toHaveAttribute('aria-busy', 'true')
    await expect.element(email).toHaveAttribute('readonly')

    email.element().focus()
    await userEvent.keyboard('{Enter}{Enter}')
    const element = email.element()

    if (!(element instanceof HTMLInputElement)) {
        throw new TypeError('Expected an email input')
    }

    // Even a second submit event cannot bypass the disabled button.
    element.form?.requestSubmit()
    element.form?.requestSubmit()
    expect(request).toHaveBeenCalledTimes(1)
    expect(onContinue).not.toHaveBeenCalled()

    pending.resolve(new Response(null, { status: 202 }))
    await expect
        .poll(() => onContinue.mock.calls)
        .toEqual([[{ email: 'participant@example.com', accepted: true }]])
    await expect.element(email).toHaveValue('participant@example.com')
})

it.each<Locale>(['ru', 'en'])(
    '202 передаёт email в следующий шаг на %s без обещания доставки или входа',
    async (locale) => {
        const labels = getMessages(locale).auth
        const request = mockRequest()
        request.mockResolvedValue(new Response(null, { status: 202 }))
        const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)
        const email = screen.getByRole('textbox', { name: labels.email })

        await email.fill('participant@example.com')
        email.element().focus()
        await userEvent.keyboard('{Tab}{Enter}')

        const heading = screen.getByRole('heading', { name: labels.codeTitle })
        await expect.element(heading).toBeVisible()
        await expect.element(heading).toHaveFocus()
        await expect.element(screen.getByRole('status')).toHaveTextContent(labels.accepted)
        await expect
            .element(screen.getByText('participant@example.com', { exact: true }))
            .toBeVisible()
        await expect
            .element(screen.getByText(labels.notAuthenticated, { exact: true }))
            .toBeVisible()
        expect(request).toHaveBeenCalledExactlyOnceWith('/api/participant/email-codes', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ email: 'participant@example.com' }),
            cache: 'no-store',
        })
        // The moved test path itself contains "participant-session"; only the
        // email must never appear in the URL, raw or encoded.
        expect(globalThis.location.href).not.toContain('participant@example.com')
        expect(globalThis.location.href).not.toContain(
            encodeURIComponent('participant@example.com'),
        )
        await expect
            .element(screen.getByRole('button', { name: labels.sendCode }))
            .not.toBeInTheDocument()
    },
)

it.each([null, '45'])(
    'показывает 429 и Retry-After=%s, сохраняет email и повторяет только явно',
    async (retryAfter) => {
        const labels = getMessages('en').auth
        const request = mockRequest()
        request.mockResolvedValue(
            new Response(null, {
                status: 429,
                headers: retryAfter === null ? {} : { 'Retry-After': retryAfter },
            }),
        )
        const onContinue = vi.fn()
        const screen = await render(<AuthEmail labels={labels} onContinue={onContinue} />)
        const email = screen.getByRole('textbox', { name: labels.email })

        await email.fill('participant@example.com')
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await expect.element(screen.getByRole('alert')).toBeVisible()
        await expect.element(screen.getByText(labels.rateLimited, { exact: true })).toBeVisible()
        const expectedHint =
            retryAfter === null
                ? labels.rateLimited
                : labels.retryAfter.replace('{seconds}', retryAfter)
        await expect.element(screen.getByText(expectedHint, { exact: true })).toBeVisible()
        await expect.element(email).toHaveValue('participant@example.com')
        await expect.element(screen.getByRole('button', { name: labels.sendCode })).toBeEnabled()
        expect(request).toHaveBeenCalledTimes(1)
        expect(onContinue).not.toHaveBeenCalled()

        request.mockResolvedValue(new Response(null, { status: 202 }))
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await expect
            .poll(() => onContinue.mock.calls)
            .toEqual([[{ email: 'participant@example.com', accepted: true }]])
        expect(request).toHaveBeenCalledTimes(2)
    },
)

it('безопасно объясняет сетевой сбой, сохраняет адрес и разрешает явный повтор', async () => {
    const labels = getMessages('ru').auth
    const request = mockRequest()
    request.mockRejectedValue(new Error('PRIVATE upstream diagnostics'))
    const onContinue = vi.fn()
    const screen = await render(<AuthEmail labels={labels} onContinue={onContinue} />)
    const email = screen.getByRole('textbox', { name: labels.email })

    await email.fill('participant@example.com')
    await screen.getByRole('button', { name: labels.sendCode }).click()
    await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.networkError)
    await expect.element(screen.getByRole('alert')).not.toHaveTextContent('PRIVATE')
    await expect.element(email).toHaveValue('participant@example.com')
    expect(request).toHaveBeenCalledTimes(1)
    expect(onContinue).not.toHaveBeenCalled()

    request.mockResolvedValue(new Response(null, { status: 202 }))
    await screen.getByRole('button', { name: labels.sendCode }).click()
    await expect
        .poll(() => onContinue.mock.calls)
        .toEqual([[{ email: 'participant@example.com', accepted: true }]])
})

it('после потерянного ответа позволяет перейти к коду без второго запроса и без принятого исхода', async () => {
    const labels = getMessages('en').auth
    const request = mockRequest()
    request.mockRejectedValue(new TypeError('Network failure'))
    const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)

    await screen.getByRole('textbox', { name: labels.email }).fill('participant@example.com')
    await screen.getByRole('button', { name: labels.sendCode }).click()
    await screen.getByRole('button', { name: labels.continueWithCode }).click()

    await expect.element(screen.getByRole('heading', { name: labels.codeTitle })).toBeVisible()
    await expect.element(screen.getByRole('status')).toHaveTextContent(labels.networkError)
    await expect.element(screen.getByText('participant@example.com', { exact: true })).toBeVisible()
    await expect.element(screen.getByText(labels.notAuthenticated, { exact: true })).toBeVisible()
    expect(request).toHaveBeenCalledTimes(1)
})

it.each([200, 201, 403, 500, 502])(
    'не считает HTTP %s принятием запроса кода и не показывает тело ответа',
    async (status) => {
        const labels = getMessages('en').auth
        const request = mockRequest()
        request.mockResolvedValue(new Response('PRIVATE server response', { status }))
        const onContinue = vi.fn()
        const screen = await render(<AuthEmail labels={labels} onContinue={onContinue} />)

        await screen.getByRole('textbox', { name: labels.email }).fill('participant@example.com')
        await screen.getByRole('button', { name: labels.sendCode }).click()

        await expect
            .element(screen.getByRole('alert'))
            .toHaveTextContent(status === 403 ? labels.codeRequestForbidden : labels.networkError)
        await expect.element(screen.getByRole('alert')).not.toHaveTextContent('PRIVATE')
        expect(onContinue).not.toHaveBeenCalled()
    },
)

it('связывает ошибку Identity 422 с полем и сохраняет адрес', async () => {
    const labels = getMessages('en').auth
    const request = mockRequest()
    request.mockResolvedValue(new Response(null, { status: 422 }))
    const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)
    const email = screen.getByRole('textbox', { name: labels.email })

    await email.fill('participant@example.com')
    await screen.getByRole('button', { name: labels.sendCode }).click()
    await expect.element(screen.getByRole('alert')).toHaveTextContent(labels.emailInvalid)
    await expect.element(email).toHaveAccessibleDescription(labels.emailInvalid)
    await expect.element(email).toHaveValue('participant@example.com')
})

it('сохраняет доступность поля и основной кнопки на узком экране', async () => {
    const labels = getMessages('en').auth
    await page.viewport(320, 700)

    try {
        const screen = await render(<AuthFlow labels={labels} returnPath="/en" />)
        const email = screen.getByRole('textbox', { name: labels.email })
        await email.fill('participant@example.com')
        email.element().focus()
        await userEvent.tab()
        const submit = screen.getByRole('button', { name: labels.sendCode })
        await expect.element(submit).toHaveFocus()
        await expect.element(email).toBeVisible()
        await expect.element(submit).toBeVisible()
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(globalThis.innerWidth)
    } finally {
        await page.viewport(1280, 720)
    }
})

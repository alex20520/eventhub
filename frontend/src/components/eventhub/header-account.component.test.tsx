import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { HeaderAccount } from '#/components/eventhub/header-account'
import { getMessages } from '#/i18n/messages'
import { participantAccessDisabledKey } from '#/modules/participant-session/operation-context'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'

const labels = getMessages('en')
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const identity = () => Response.json({ user: { id: ownerUserId, email: 'person@example.test' } })

function content() {
    return (
        <>
            <HeaderAccount locale="en" />
            <ParticipantSessionBoundary labels={labels.auth} returnPath="/en">
                <p>Private participant</p>
            </ParticipantSessionBoundary>
        </>
    )
}

beforeEach(async () => {
    sessionStorage.clear()
    await page.viewport(1280, 720)
})
afterEach(() => sessionStorage.clear())

it('обновляет сохранённую шапку после входа и выхода через границу страницы', async () => {
    let authenticated = false
    vi.mocked(fetch).mockImplementation(async (input, init) => {
        if (input === '/api/participant/sessions') {
            authenticated = true
            return Response.json({ authenticated: true }, { status: 201 })
        }

        if (input === '/api/participant/email-codes') {
            return new Response(null, { status: 202 })
        }

        if (init?.method === 'DELETE') {
            return new Response(null, { status: 204 })
        }
        return authenticated ? identity() : new Response(null, { status: 401 })
    })
    const screen = await render(content())
    await expect
        .element(screen.getByRole('link', { name: labels.shell.signIn }))
        .toHaveAttribute('href', '/en/auth')
    await screen.getByRole('textbox', { name: labels.auth.email }).fill('person@example.test')
    await screen.getByRole('button', { name: labels.auth.sendCode }).click()
    await screen.getByRole('textbox', { name: labels.auth.code }).fill('012345')
    await screen.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect
        .element(screen.getByRole('button', { name: labels.shell.accountMenu }))
        .toBeVisible()
    await expect.element(screen.getByText('Private participant')).toBeVisible()
    await screen.getByRole('button', { name: labels.auth.signOut }).click()
    await expect.element(screen.getByRole('link', { name: labels.shell.signIn })).toBeVisible()
    await expect.element(screen.getByText('Private participant')).not.toBeInTheDocument()
})

it('скрывает приватное содержимое до ответа выхода из шапки и сохраняет запрет после потери ответа', async () => {
    let rejectLogout: (reason: Error) => void = () => undefined
    const pendingLogout = new Promise<Response>((_resolve, reject) => {
        rejectLogout = reject
    })
    vi.mocked(fetch).mockImplementation(async (_input, init) =>
        init?.method === 'DELETE' ? pendingLogout : identity(),
    )
    const screen = await render(content())
    await expect.element(screen.getByText('Private participant')).toBeVisible()
    await screen.getByRole('button', { name: labels.shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: labels.auth.signOut }).click()
    await expect.element(screen.getByText('Private participant')).not.toBeInTheDocument()
    await expect
        .element(screen.getByRole('button', { name: labels.auth.checkingSession }))
        .toBeDisabled()
    rejectLogout(new Error('Response lost'))
    await expect.element(screen.getByText(labels.auth.revokeUnconfirmed)).toBeVisible()
    await expect.element(screen.getByRole('link', { name: labels.shell.signIn })).toBeVisible()
    expect(sessionStorage.getItem(participantAccessDisabledKey)).toBe('revokeUnconfirmed')
    await screen.unmount()
    const reloaded = await render(content())
    await expect.element(reloaded.getByText('Private participant')).not.toBeInTheDocument()
    await expect.element(reloaded.getByRole('link', { name: labels.shell.signIn })).toBeVisible()
})

it('не восстанавливает меню и приватные данные запоздалым чтением сессии после выхода', async () => {
    let resolveRead: (response: Response) => void = () => undefined
    const pendingRead = new Promise<Response>((resolve) => {
        resolveRead = resolve
    })
    // Первый GET принадлежит шапке; граница страницы уже получила подтверждение.
    const request = vi
        .mocked(fetch)
        .mockReturnValueOnce(pendingRead)
        .mockResolvedValueOnce(identity())
        .mockResolvedValueOnce(new Response(null, { status: 204 }))
    const screen = await render(content())
    await expect.element(screen.getByText('Private participant')).toBeVisible()
    await screen.getByRole('button', { name: labels.auth.signOut }).click()
    await expect.element(screen.getByRole('link', { name: labels.shell.signIn })).toBeVisible()
    resolveRead(identity())
    await expect.poll(() => request.mock.settledResults[0]?.type).toBe('fulfilled')
    await expect
        .element(screen.getByRole('button', { name: labels.shell.accountMenu }))
        .not.toBeInTheDocument()
    await expect.element(screen.getByText('Private participant')).not.toBeInTheDocument()
})

it('показывает мобильную навигацию в меню профиля и выход последним', async () => {
    await page.viewport(390, 844)
    vi.mocked(fetch).mockImplementation(async () => identity())
    const screen = await render(<HeaderAccount locale="en" />)
    await screen.getByRole('button', { name: labels.shell.accountMenu }).click()
    const items = page.getByRole('menuitem')
    await expect.element(items.nth(0)).toHaveTextContent(labels.shell.catalog)
    await expect.element(items.nth(1)).toHaveTextContent(labels.shell.myEvents)
    await expect.element(items.nth(2)).toHaveTextContent(labels.auth.signOut)
})

import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { SiteHeader } from '#/components/eventhub/site-header'
import { getMessages } from '#/i18n/messages'
import { participantAccessDisabledKey } from '#/modules/participant-session/operation-context'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { nextNavigationMock } from '#/tests/mocks/next-navigation'
import { requestEmailCodeAction, signOutAction, verifyEmailCodeAction } from '@/participant-actions'

vi.mock('#/i18n/actions', () => ({ setLocale: vi.fn() }))

const labels = getMessages('en')
const ownerUserId = '019b1000-0000-7000-8000-000000000001'
const identity = (roles: string[] = []) =>
    Response.json({ user: { id: ownerUserId, email: 'person@example.test', roles } })

function content() {
    return (
        <>
            <SiteHeader locale="en" />
            <ParticipantSessionBoundary labels={labels.auth} returnPath="/en">
                <p>Private participant</p>
            </ParticipantSessionBoundary>
        </>
    )
}

beforeEach(async () => {
    sessionStorage.clear()
    vi.mocked(requestEmailCodeAction).mockReset().mockResolvedValue({ status: 'accepted' })
    vi.mocked(verifyEmailCodeAction).mockReset()
    vi.mocked(signOutAction).mockReset().mockResolvedValue({ confirmed: true })
    await page.viewport(1280, 720)
})
afterEach(() => sessionStorage.clear())

it('обновляет сохранённую шапку после входа через границу страницы и выхода из меню', async () => {
    let authenticated = false
    vi.mocked(verifyEmailCodeAction).mockImplementation(async () => {
        authenticated = true
        return 'accepted'
    })
    vi.mocked(fetch).mockImplementation(async () => {
        return authenticated ? identity(['ROLE_ORGANIZER']) : new Response(null, { status: 401 })
    })
    const screen = await render(content())
    await expect
        .element(screen.getByRole('link', { name: labels.shell.signIn }))
        .toHaveAttribute('href', '/en/auth')
    await expect
        .element(screen.getByRole('link', { name: labels.shell.organizer }))
        .not.toBeInTheDocument()
    await screen.getByRole('textbox', { name: labels.auth.email }).fill('person@example.test')
    await screen.getByRole('button', { name: labels.auth.sendCode }).click()
    await screen.getByRole('textbox', { name: labels.auth.code }).fill('012345')
    await screen.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect
        .element(screen.getByRole('button', { name: labels.shell.accountMenu }))
        .toBeVisible()
    await expect.element(screen.getByText('Private participant')).toBeVisible()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.organizer }))
        .toHaveAttribute('href', '/en/organizer')
    await screen.getByRole('button', { name: labels.shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: labels.auth.signOut }).click()
    await expect.element(screen.getByRole('link', { name: labels.shell.signIn })).toBeVisible()
    await expect.element(screen.getByText('Private participant')).not.toBeInTheDocument()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.organizer }))
        .not.toBeInTheDocument()
})

it('скрывает приватное содержимое до ответа выхода из шапки и сохраняет запрет после потери ответа', async () => {
    let rejectLogout: (reason: Error) => void = () => undefined
    const pendingLogout = new Promise<Response>((_resolve, reject) => {
        rejectLogout = reject
    })
    vi.mocked(signOutAction).mockImplementation(async () => {
        await pendingLogout
        return { confirmed: true }
    })
    vi.mocked(fetch).mockImplementation(async () => identity(['ROLE_ADMIN']))
    const screen = await render(content())
    await expect.element(screen.getByText('Private participant')).toBeVisible()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .toBeVisible()
    await screen.getByRole('button', { name: labels.shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: labels.auth.signOut }).click()
    await expect.element(screen.getByText('Private participant')).not.toBeInTheDocument()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .not.toBeInTheDocument()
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

it('не восстанавливает меню и приватные данные запоздалым чтением после выхода в другой вкладке', async () => {
    let resolveRead: (response: Response) => void = () => undefined
    const pendingRead = new Promise<Response>((resolve) => {
        resolveRead = resolve
    })
    // Первый GET принадлежит шапке; граница страницы уже получила подтверждение.
    const request = vi
        .mocked(fetch)
        .mockReturnValueOnce(pendingRead)
        .mockResolvedValueOnce(identity())
    const screen = await render(content())
    await expect.element(screen.getByText('Private participant')).toBeVisible()
    globalThis.dispatchEvent(
        new StorageEvent('storage', {
            key: 'eventhub-participant-cookie-change',
            newValue: 'signedOut',
        }),
    )
    await expect.element(screen.getByRole('link', { name: labels.shell.signIn })).toBeVisible()
    resolveRead(identity(['ROLE_ADMIN']))
    await expect.poll(() => request.mock.settledResults[0]?.type).toBe('fulfilled')
    await expect
        .element(screen.getByRole('button', { name: labels.shell.accountMenu }))
        .not.toBeInTheDocument()
    await expect.element(screen.getByText('Private participant')).not.toBeInTheDocument()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .not.toBeInTheDocument()
})

it('показывает мобильную навигацию в меню профиля и выход последним', async () => {
    await page.viewport(390, 844)
    vi.mocked(fetch).mockImplementation(async () => identity())
    const screen = await render(<SiteHeader locale="en" />)
    await screen.getByRole('button', { name: labels.shell.accountMenu }).click()
    const items = page.getByRole('menuitem')
    await expect.element(items.nth(0)).toHaveTextContent(labels.shell.catalog)
    await expect.element(items.nth(1)).toHaveTextContent(labels.shell.myEvents)
    await expect.element(items.nth(2)).toHaveTextContent(labels.auth.signOut)
})

it.each(['ru', 'en'] as const)(
    'показывает обе роли и вложенный активный маршрут в desktop/mobile (%s)',
    async (locale) => {
        const { shell } = getMessages(locale)
        nextNavigationMock.pathname = `/${locale}/organizer/events/123/participants`
        vi.mocked(fetch).mockResolvedValue(identity(['ROLE_ORGANIZER', 'ROLE_ADMIN']))
        const screen = await render(<SiteHeader locale={locale} />)
        const desktopLinks = screen
            .getByRole('navigation', { name: shell.navigation })
            .getByRole('link')
        await expect.element(desktopLinks.nth(0)).toHaveTextContent(shell.catalog)
        await expect.element(desktopLinks.nth(1)).toHaveTextContent(shell.myEvents)
        await expect.element(desktopLinks.nth(2)).toHaveTextContent(shell.organizer)
        await expect.element(desktopLinks.nth(2)).toHaveAttribute('href', `/${locale}/organizer`)
        await expect.element(desktopLinks.nth(2)).toHaveAttribute('aria-current', 'location')
        await expect.element(desktopLinks.nth(3)).toHaveTextContent(shell.administration)
        await expect.element(desktopLinks.nth(3)).toHaveAttribute('href', `/${locale}/admin`)
        expect(fetch).toHaveBeenCalledTimes(1)

        await page.viewport(390, 844)
        await screen.getByRole('button', { name: shell.accountMenu }).click()
        const mobileLinks = page.getByRole('menuitem')
        await expect.element(mobileLinks.nth(0)).toHaveTextContent(shell.catalog)
        await expect.element(mobileLinks.nth(1)).toHaveTextContent(shell.myEvents)
        await expect.element(mobileLinks.nth(2)).toHaveTextContent(shell.organizer)
        await expect.element(mobileLinks.nth(2)).toHaveAttribute('href', `/${locale}/organizer`)
        await expect.element(mobileLinks.nth(2)).toHaveAttribute('aria-current', 'location')
        await expect.element(mobileLinks.nth(3)).toHaveTextContent(shell.administration)
        await expect.element(mobileLinks.nth(3)).toHaveAttribute('href', `/${locale}/admin`)
        await expect.element(mobileLinks.nth(4)).toHaveTextContent(getMessages(locale).auth.signOut)
    },
)

it('заменяет роли сохранённой шапки при смене аккаунта в другой вкладке', async () => {
    vi.mocked(fetch).mockResolvedValue(identity(['ROLE_ADMIN']))
    const screen = await render(<SiteHeader locale="en" />)
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .toBeVisible()
    let resolveRead: (response: Response) => void = () => undefined
    vi.mocked(fetch).mockReturnValue(
        new Promise<Response>((resolve) => {
            resolveRead = resolve
        }),
    )
    globalThis.dispatchEvent(
        new StorageEvent('storage', {
            key: 'eventhub-participant-cookie-change',
            newValue: 'login',
        }),
    )
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .not.toBeInTheDocument()
    resolveRead(
        Response.json({
            user: { id: 'another-owner', email: 'other@example.test', roles: ['ROLE_ORGANIZER'] },
        }),
    )
    await expect.element(screen.getByRole('link', { name: labels.shell.organizer })).toBeVisible()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .not.toBeInTheDocument()

    vi.mocked(fetch).mockResolvedValue(identity(['ROLE_PARTICIPANT']))
    globalThis.dispatchEvent(
        new StorageEvent('storage', {
            key: 'eventhub-participant-cookie-change',
            newValue: 'login',
        }),
    )
    await expect
        .element(screen.getByRole('button', { name: labels.shell.accountMenu }))
        .toBeVisible()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.organizer }))
        .not.toBeInTheDocument()
    await expect
        .element(screen.getByRole('link', { name: labels.shell.administration }))
        .not.toBeInTheDocument()
})

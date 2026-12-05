import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { HeaderAccount } from '#/components/eventhub/header-account'
import { getMessages } from '#/i18n/messages'
import {
    participantAccessDisabledKey,
    participantOperationContextKey,
} from '#/modules/participant-session/operation-context'
import { ParticipantSessionBoundary } from '#/modules/participant-session/participant-session-boundary'
import { useParticipantSession } from '#/modules/participant-session/session-context'
import { useParticipantSessionController } from '#/modules/participant-session/use-participant-session-controller'
import { nextRouterMock } from '#/tests/mocks/next-navigation'
import { requestEmailCodeAction, signOutAction, verifyEmailCodeAction } from '@/participant-actions'

const labels = getMessages('en').auth
const returnPath = '/en/events/event-42/registration'
const owner = '019b1000-0000-7000-8000-000000000001'
const otherOwner = '019b1000-0000-7000-8000-000000000002'

function identity(id = owner) {
    return Response.json({
        user: { id, email: `${id}@example.test` },
        expiresAt: '2099-01-01T00:00:00Z',
    })
}

function saveContext() {
    const saved = JSON.stringify({ ownerUserId: owner, pending: 'opaque-operation-context' })
    sessionStorage.setItem(participantOperationContextKey, saved)
    return saved
}

function ProtectedAction({
    operation,
    operationOwner,
}: {
    operationOwner?: string
    operation: () => Promise<Response>
}) {
    const session = useParticipantSession()
    return (
        <>
            <input aria-label="Private draft" defaultValue="" />
            <button
                type="button"
                onClick={() => {
                    void session.runProtected(operationOwner ?? session.ownerUserId, operation)
                }}
            >
                Protected action
            </button>
        </>
    )
}

function boundary(
    operation: () => Promise<Response> = vi.fn(async () => new Response(null, { status: 204 })),
    operationOwner?: string,
) {
    return (
        <ParticipantSessionBoundary labels={labels} returnPath={returnPath}>
            <ProtectedAction operation={operation} operationOwner={operationOwner} />
        </ParticipantSessionBoundary>
    )
}

function serverContent(serverOwner = owner, text = 'Private A') {
    return (
        <ParticipantSessionBoundary
            expectedOwnerUserId={serverOwner}
            labels={labels}
            returnPath={returnPath}
        >
            <p>{text}</p>
        </ParticipantSessionBoundary>
    )
}

function AccountMenu() {
    const session = useParticipantSessionController()
    return <HeaderAccount locale="en" links={[]} session={session} />
}

function boundaryWithAccountMenu(operation?: () => Promise<Response>) {
    return (
        <>
            <AccountMenu />
            {boundary(operation)}
        </>
    )
}

beforeEach(() => {
    localStorage.clear()
    sessionStorage.clear()
    vi.mocked(requestEmailCodeAction).mockReset().mockResolvedValue({ status: 'accepted' })
    vi.mocked(signOutAction).mockReset().mockResolvedValue({ confirmed: true })
    vi.mocked(verifyEmailCodeAction).mockReset().mockResolvedValue('accepted')
})
afterEach(() => {
    localStorage.clear()
    sessionStorage.clear()
})

it('renders authenticated content and continuation without adding a sign-out button', async () => {
    vi.mocked(fetch).mockResolvedValue(identity())
    const screen = await render(
        <ParticipantSessionBoundary labels={labels} returnPath={returnPath} />,
    )
    await expect
        .element(screen.getByRole('link', { name: labels.continue }))
        .toHaveAttribute('href', returnPath)
    await expect
        .element(screen.getByRole('button', { name: labels.signOut }))
        .not.toBeInTheDocument()

    await screen.rerender(boundary())
    await expect.element(screen.getByRole('button', { name: 'Protected action' })).toBeVisible()
    await expect
        .element(screen.getByRole('button', { name: labels.signOut }))
        .not.toBeInTheDocument()
})

it('stops before a protected action when the fresh session read is 401 and preserves suspended context', async () => {
    const saved = saveContext()
    const operation = vi.fn(async () => new Response(null, { status: 204 }))
    vi.mocked(fetch)
        .mockResolvedValueOnce(identity())
        .mockResolvedValueOnce(new Response(null, { status: 401 }))
    const screen = await render(boundary(operation))
    await screen.getByRole('button', { name: 'Protected action' }).click()
    await expect.element(screen.getByText(labels.sessionExpired)).toBeVisible()
    await expect.element(screen.getByRole('textbox', { name: labels.email })).toBeVisible()
    expect(operation).not.toHaveBeenCalled()
    expect(sessionStorage.getItem(participantOperationContextKey)).toBe(saved)
    expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
        '/api/participant/session',
        '/api/participant/session',
    ])
})

it('does not expose protected children when the initial read is 401', async () => {
    vi.mocked(fetch).mockResolvedValueOnce(new Response(null, { status: 401 }))
    const screen = await render(boundary())
    await expect.element(screen.getByRole('textbox', { name: labels.email })).toBeVisible()
    await expect
        .element(screen.getByRole('button', { name: 'Protected action' }))
        .not.toBeInTheDocument()
})

it('drops private form state and refuses the old operation if the owner changes at preflight', async () => {
    saveContext()
    const operation = vi.fn(async () => new Response(null, { status: 204 }))
    vi.mocked(fetch).mockResolvedValueOnce(identity()).mockResolvedValueOnce(identity(otherOwner))
    const screen = await render(boundary(operation))
    await screen.getByRole('textbox', { name: 'Private draft' }).fill('previous draft')
    await screen.getByRole('button', { name: 'Protected action' }).click()
    await expect.element(screen.getByRole('textbox', { name: 'Private draft' })).toHaveValue('')
    expect(operation).not.toHaveBeenCalled()
    expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
})

it.each([
    {
        code: 'session_context_changed',
        currentOwner: otherOwner,
        reconciliationStatus: 200,
        status: 409,
    },
    {
        code: 'participant_owner_mismatch',
        currentOwner: otherOwner,
        reconciliationStatus: 200,
        status: 409,
    },
    {
        code: 'participant_owner_mismatch',
        currentOwner: otherOwner,
        reconciliationStatus: 502,
        status: 409,
    },
    {
        code: 'participant_owner_precondition_required',
        currentOwner: owner,
        reconciliationStatus: 200,
        status: 428,
    },
])(
    'removes old-owner PII before reconciling $code ($reconciliationStatus), without revoking the session',
    async ({ code, currentOwner, reconciliationStatus, status }) => {
        saveContext()
        let resolveRead: (response: Response) => void = () => undefined
        const pendingRead = new Promise<Response>((resolve) => {
            resolveRead = resolve
        })
        const operation = vi.fn(async () => Response.json({ error: { code } }, { status }))
        vi.mocked(fetch)
            .mockResolvedValueOnce(identity())
            .mockResolvedValueOnce(identity())
            .mockReturnValueOnce(pendingRead)
        const screen = await render(boundary(operation))
        await screen.getByRole('textbox', { name: 'Private draft' }).fill('A private draft')
        await screen.getByRole('button', { name: 'Protected action' }).click()

        await expect
            .element(screen.getByRole('status', { name: labels.checkingSession }))
            .toBeVisible()
        await expect
            .element(screen.getByRole('textbox', { name: 'Private draft' }))
            .not.toBeInTheDocument()
        expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
        resolveRead(
            reconciliationStatus === 200
                ? identity(currentOwner)
                : new Response(null, { status: reconciliationStatus }),
        )

        const reconciledUI =
            reconciliationStatus === 200
                ? screen.getByRole('textbox', { name: 'Private draft' })
                : screen.getByText(labels.sessionUnavailable)
        await expect.element(reconciledUI).toBeVisible()
        expect(
            screen
                .getByRole('textbox', { name: 'Private draft' })
                .elements()
                .map((input) => (input as HTMLInputElement).value),
        ).toStrictEqual(reconciliationStatus === 200 ? [''] : [])

        expect(operation).toHaveBeenCalledTimes(1)
        expect(fetch).toHaveBeenCalledTimes(3)
        expect(
            vi.mocked(fetch).mock.calls.every(([, options]) => options?.method !== 'DELETE'),
        ).toBe(true)
    },
)

it.each(['not-json', 'null', '[]', '{"ownerUserId":42}'])(
    'removes untrusted operation context %s before exposing protected work',
    async (saved) => {
        sessionStorage.setItem(participantOperationContextKey, saved)
        vi.mocked(fetch).mockResolvedValueOnce(identity())
        const screen = await render(boundary())
        await expect.element(screen.getByRole('button', { name: 'Protected action' })).toBeVisible()
        expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
    },
)

it('blocks a 401 operation locally without revoking a newer session or retrying', async () => {
    const saved = saveContext()
    const operation = vi.fn(async () => new Response(null, { status: 401 }))
    vi.mocked(fetch).mockResolvedValueOnce(identity()).mockResolvedValueOnce(identity())
    const screen = await render(boundary(operation))
    await screen.getByRole('button', { name: 'Protected action' }).click()
    await expect.element(screen.getByText(labels.sessionExpired)).toBeVisible()
    expect(operation).toHaveBeenCalledTimes(1)
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(vi.mocked(fetch).mock.calls.every(([, options]) => options?.method !== 'DELETE')).toBe(
        true,
    )
    expect(sessionStorage.getItem(participantOperationContextKey)).toBe(saved)
})

it('hides server A data when the current identity is B, refreshes once and accepts B props only after verification', async () => {
    vi.mocked(fetch).mockImplementation(async () => identity(otherOwner))
    const screen = await render(serverContent())
    await expect.element(screen.getByText(labels.sessionChanged)).toBeVisible()
    await expect.element(screen.getByText('Private A')).not.toBeInTheDocument()
    expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)

    await screen.rerender(serverContent())
    expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)
    await expect.element(screen.getByText('Private A')).not.toBeInTheDocument()

    await screen.rerender(serverContent(otherOwner, 'Private B'))
    await expect.element(screen.getByText('Private B')).toBeVisible()
    await expect.element(screen.getByText('Private A')).not.toBeInTheDocument()
    expect(fetch).toHaveBeenCalledTimes(2)
    expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)

    await screen.rerender(serverContent())
    await expect.element(screen.getByText(labels.sessionChanged)).toBeVisible()
    await expect.element(screen.getByText('Private A')).not.toBeInTheDocument()
    expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)
})

it('hides both old and new content until a changed server owner prop is verified again', async () => {
    let resolveRead: (response: Response) => void = () => undefined
    const pendingRead = new Promise<Response>((resolve) => {
        resolveRead = resolve
    })
    vi.mocked(fetch).mockResolvedValueOnce(identity()).mockReturnValueOnce(pendingRead)
    const screen = await render(serverContent())
    await expect.element(screen.getByText('Private A')).toBeVisible()
    await screen.rerender(serverContent(otherOwner, 'Private B'))
    await expect.element(screen.getByRole('status', { name: labels.checkingSession })).toBeVisible()
    await expect.element(screen.getByText('Private A')).not.toBeInTheDocument()
    await expect.element(screen.getByText('Private B')).not.toBeInTheDocument()

    resolveRead(identity(otherOwner))
    await expect.element(screen.getByText('Private B')).toBeVisible()
    expect(nextRouterMock.refresh).not.toHaveBeenCalled()
})

it.each(['expired', 'signedOut'] as const)(
    'requires fresh verification after %s and allows the same owner only after an explicit action',
    async (block) => {
        sessionStorage.setItem(participantAccessDisabledKey, block)
        const saved = block === 'expired' ? saveContext() : null
        const operation = vi.fn(async () => new Response(null, { status: 204 }))
        vi.mocked(fetch).mockResolvedValueOnce(identity()).mockResolvedValueOnce(identity())
        const screen = await render(boundary(operation))
        await screen.getByRole('textbox', { name: labels.email }).fill('person@example.com')
        await screen.getByRole('button', { name: labels.sendCode }).click()
        await screen.getByRole('textbox', { name: labels.code }).fill('123456')
        expect(operation).not.toHaveBeenCalled()
        expect(nextRouterMock.replace).not.toHaveBeenCalled()
        expect(verifyEmailCodeAction).not.toHaveBeenCalled()
        await screen.getByRole('button', { name: labels.verifyCode }).click()
        await expect
            .poll(() => vi.mocked(nextRouterMock.replace).mock.calls)
            .toStrictEqual([[returnPath]])
        expect(operation).not.toHaveBeenCalled()
        expect(sessionStorage.getItem(participantOperationContextKey)).toBe(saved)
        expect(sessionStorage.getItem(participantAccessDisabledKey)).toBeNull()
        expect(requestEmailCodeAction).toHaveBeenCalledExactlyOnceWith('person@example.com')
        expect(verifyEmailCodeAction).toHaveBeenCalledExactlyOnceWith(
            'person@example.com',
            '123456',
        )
        expect(vi.mocked(fetch).mock.calls.map(([url]) => url)).toStrictEqual([
            '/api/participant/session',
        ])
        await screen.getByRole('button', { name: 'Protected action' }).click()
        await expect.poll(() => operation.mock.calls.length).toBe(1)
        expect(fetch).toHaveBeenLastCalledWith('/api/participant/session', {
            credentials: 'same-origin',
            cache: 'no-store',
        })
    },
)

it('discards another owner’s suspended context after login and refuses their stale action', async () => {
    sessionStorage.setItem(participantAccessDisabledKey, 'expired')
    saveContext()
    const operation = vi.fn(async () => new Response(null, { status: 204 }))
    vi.mocked(fetch)
        .mockResolvedValueOnce(identity(otherOwner))
        .mockResolvedValueOnce(identity(otherOwner))
    const screen = await render(boundary(operation, owner))
    await screen.getByRole('textbox', { name: labels.email }).fill('other@example.com')
    await screen.getByRole('button', { name: labels.sendCode }).click()
    await screen.getByRole('textbox', { name: labels.code }).fill('654321')
    await screen.getByRole('button', { name: labels.verifyCode }).click()
    await screen.getByRole('button', { name: 'Protected action' }).click()
    expect(operation).not.toHaveBeenCalled()
    expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
})

it('does not continue when the post-verification session read fails', async () => {
    sessionStorage.setItem(participantAccessDisabledKey, 'expired')
    const operation = vi.fn(async () => new Response(null, { status: 204 }))
    vi.mocked(fetch).mockResolvedValueOnce(new Response(null, { status: 502 }))
    const screen = await render(boundary(operation))
    await screen.getByRole('textbox', { name: labels.email }).fill('person@example.com')
    await screen.getByRole('button', { name: labels.sendCode }).click()
    await screen.getByRole('textbox', { name: labels.code }).fill('123456')
    await screen.getByRole('button', { name: labels.verifyCode }).click()
    await expect.element(screen.getByText(labels.sessionUnavailable)).toBeVisible()
    expect(operation).not.toHaveBeenCalled()
    expect(nextRouterMock.replace).not.toHaveBeenCalled()
})

it.each(['confirmed', 'unconfirmed', 'network'] as const)(
    'clears context and local access on logout with %s, confirming only known outcomes',
    async (outcome) => {
        saveContext()
        const request = vi.mocked(fetch).mockResolvedValue(identity())

        if (outcome === 'network') {
            vi.mocked(signOutAction).mockRejectedValueOnce(new Error('Connection lost'))
        } else {
            vi.mocked(signOutAction).mockResolvedValueOnce({ confirmed: outcome === 'confirmed' })
        }

        const screen = await render(boundaryWithAccountMenu())
        await screen.getByRole('button', { name: getMessages('en').shell.accountMenu }).click()
        await page.getByRole('menuitem', { name: labels.signOut }).click()
        const confirmed = outcome === 'confirmed'
        await expect
            .element(screen.getByText(confirmed ? labels.signedOut : labels.revokeUnconfirmed))
            .toBeVisible()
        expect(sessionStorage.getItem(participantOperationContextKey)).toBeNull()
        expect(sessionStorage.getItem(participantAccessDisabledKey)).toBe(
            confirmed ? 'signedOut' : 'revokeUnconfirmed',
        )
        expect(signOutAction).toHaveBeenCalledExactlyOnceWith()
        await expect
            .element(screen.getByRole('button', { name: 'Protected action' }))
            .not.toBeInTheDocument()
        await screen.unmount()
        const reloaded = await render(boundary())
        await expect
            .element(reloaded.getByText(confirmed ? labels.signedOut : labels.revokeUnconfirmed))
            .toBeVisible()
        expect(request).toHaveBeenCalledTimes(2)
    },
)

it('rejects a stale preflight response after logout', async () => {
    let resolveRead: (response: Response) => void = () => undefined
    const pendingRead = new Promise<Response>((resolve) => {
        resolveRead = resolve
    })
    const operation = vi.fn(async () => new Response(null, { status: 204 }))
    const request = vi
        .mocked(fetch)
        .mockResolvedValueOnce(identity())
        .mockResolvedValueOnce(identity())
        .mockReturnValueOnce(pendingRead)
    const screen = await render(boundaryWithAccountMenu(operation))
    await screen.getByRole('button', { name: 'Protected action' }).click()
    await screen.getByRole('button', { name: getMessages('en').shell.accountMenu }).click()
    await page.getByRole('menuitem', { name: labels.signOut }).click()
    await expect.element(screen.getByText(labels.signedOut)).toBeVisible()
    resolveRead(identity())
    await expect.poll(() => request.mock.settledResults[2]?.type).toBe('fulfilled')
    expect(operation).not.toHaveBeenCalled()
    await expect
        .element(screen.getByRole('button', { name: 'Protected action' }))
        .not.toBeInTheDocument()
})

import type { ActivityProps } from 'react'

import { QueryClient } from '@tanstack/react-query'
import { Activity, StrictMode } from 'react'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { nextRouterMock } from '#/tests/mocks/next-navigation'
import { render } from '#/tests/participant-query-harness'
import { ManagementExport } from '@/[locale]/(private)/_components/management-export'
import { CabinetSessionBoundary } from '@/[locale]/(private)/cabinet/_components/cabinet-session-boundary'

const labels = getMessages('en').auth
const owner = '019b1000-0000-7000-8000-000000000001'
let previousHistory: unknown
let previousUrl: string

beforeEach(() => {
    sessionStorage.clear()
    previousHistory = globalThis.history.state
    previousUrl = globalThis.location.href
    globalThis.history.replaceState({}, '')
    vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
        Response.json({
            user: { id: owner, email: 'admin@example.test' },
            expiresAt: '2099-12-01T10:00:00Z',
        }),
    )
})

afterEach(() => {
    globalThis.history.replaceState(previousHistory, '', previousUrl)
    sessionStorage.clear()
})

function view(snapshotId = 'old', mode: ActivityProps['mode'] = 'visible') {
    return (
        <Activity mode={mode}>
            <CabinetSessionBoundary
                snapshotId={snapshotId}
                expectedOwnerUserId={owner}
                labels={labels}
                returnPath="/en/admin"
                recheckAccessOnRestore
            >
                <p>{snapshotId} private data</p>
            </CabinetSessionBoundary>
        </Activity>
    )
}

it('activity не переиспользует персональный query до нового серверного снимка той же сессии', async () => {
    const client = new QueryClient()
    const key = ['participant', owner, 'management-participants']
    client.setQueryData(key, { name: 'Private participant' })
    client.setQueryData(['public'], 'Public event')
    const screen = await render(view(), client)
    const privateData = page.getByText('old private data')
    await expect.element(privateData).toBeVisible()
    const entry: unknown = globalThis.history.state
    const url = globalThis.location.href
    globalThis.history.pushState({}, '', '/en/cabinet')
    await screen.rerender(view('old', 'hidden'))
    globalThis.history.replaceState(entry, '', url)
    await screen.rerender(view())
    await expect.element(privateData).not.toBeInTheDocument()
    expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)
    expect(client.getQueryData(key)).toBeUndefined()
    expect(client.getQueryData(['public'])).toBe('Public event')
    await screen.rerender(view('fresh'))
    await expect.element(page.getByText('fresh private data')).toBeVisible()
    await expect.element(privateData).not.toBeInTheDocument()
})

it('повтор эффектов StrictMode не запускает повторное серверное чтение', async () => {
    const client = new QueryClient()
    const key = ['participant', owner, 'management-participants']
    client.setQueryData(key, 'Current data')
    await render(<StrictMode>{view()}</StrictMode>, client)
    await expect.element(page.getByText('old private data')).toBeVisible()
    expect(nextRouterMock.refresh).not.toHaveBeenCalled()
    expect(client.getQueryData(key)).toBe('Current data')
})

it.each([false, true])(
    'pagehide persisted=%s скрывает данные, bfcache требует новый снимок',
    async (persisted) => {
        const client = new QueryClient()
        const key = ['participant', owner, 'management-participants']
        client.setQueryData(key, { name: 'Private participant' })
        const pending = Promise.withResolvers<string>()
        let signal: AbortSignal | undefined
        const pendingKey = ['participant', owner, 'pending']
        const request = client
            .query({
                queryKey: pendingKey,
                queryFn: async (context) => {
                    signal = context.signal
                    return pending.promise
                },
            })
            .catch(() => undefined)
        const screen = await render(view(), client)
        await expect.element(page.getByText('old private data')).toBeVisible()
        globalThis.dispatchEvent(new PageTransitionEvent('pagehide', { persisted }))
        expect(client.getQueryData(key)).toBeUndefined()
        expect(signal?.aborted).toBe(true)
        pending.resolve('late private data')
        await request
        expect(client.getQueryData(pendingKey)).toBeUndefined()
        await expect.element(page.getByText('old private data')).not.toBeInTheDocument()
        globalThis.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))
        expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)
        await screen.rerender(view('fresh'))
        await expect.element(page.getByText('fresh private data')).toBeVisible()
    },
)

it('обычный pageshow, focus и visibility не перечитывают серверный снимок', async () => {
    await render(view())
    await expect.element(page.getByText('old private data')).toBeVisible()
    const reads = vi.mocked(fetch).mock.calls.length
    globalThis.dispatchEvent(new PageTransitionEvent('pageshow'))
    globalThis.dispatchEvent(new Event('focus'))
    document.dispatchEvent(new Event('visibilitychange', { bubbles: true }))
    await expect.element(page.getByText('old private data')).toBeVisible()
    expect(nextRouterMock.refresh).not.toHaveBeenCalled()
    expect(fetch).toHaveBeenCalledTimes(reads)
})

it('переход в bfcache прерывает CSV и не скачивает поздний Blob после возврата', async () => {
    const text = getMessages('en').management
    const blob = new Blob(['e-mail;name;date;status\r\n'])
    const response = new Response(null, {
        headers: {
            'Content-Type': 'text/csv',
            'X-Export-Bytes': String(blob.size),
            'Content-Disposition':
                'attachment; filename="participants-12345678-1234-1234-1234-123456789abc.csv"',
        },
    })
    const pending = Promise.withResolvers<Blob>()
    const body = vi.spyOn(response, 'blob').mockReturnValue(pending.promise)
    const create = vi.spyOn(URL, 'createObjectURL')
    vi.mocked(fetch).mockImplementation(async (url) =>
        url === '/api/participant/session'
            ? Response.json({ user: { id: owner, email: 'admin@example.test' } })
            : response,
    )
    await render(
        <CabinetSessionBoundary
            snapshotId="csv"
            expectedOwnerUserId={owner}
            labels={labels}
            returnPath="/en/admin"
            recheckAccessOnRestore
        >
            <ManagementExport
                scope="admin"
                locale="en"
                eventId="event"
                status="confirmed"
                onForbidden={vi.fn()}
            />
        </CabinetSessionBoundary>,
    )
    await page.getByRole('button', { name: text.exportOpen }).click()
    await page.getByRole('button', { name: text.exportCsv, exact: true }).click()
    await vi.waitFor(() => expect(body).toHaveBeenCalledTimes(1))
    const exportRequest = vi
        .mocked(fetch)
        .mock.calls.find(
            ([url]) => typeof url === 'string' && url.includes('/participants/export?'),
        )
    globalThis.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))
    expect(exportRequest?.[1]?.signal?.aborted).toBe(true)
    pending.resolve(blob)
    await pending.promise
    globalThis.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))
    expect(nextRouterMock.refresh).toHaveBeenCalledTimes(1)
    expect(create).not.toHaveBeenCalled()
    expect(
        vi
            .mocked(fetch)
            .mock.calls.filter(
                ([url]) => typeof url === 'string' && url.includes('/participants/export?'),
            ),
    ).toHaveLength(1)
})

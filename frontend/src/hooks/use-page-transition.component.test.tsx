import { StrictMode } from 'react'
import { expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'

import { usePageTransition } from '#/hooks/use-page-transition'

function Consumer({
    listener,
    type,
}: {
    type: 'pagehide' | 'pageshow'
    listener: (event: PageTransitionEvent) => void
}) {
    usePageTransition(type, listener)
    return null
}

it.each(['pagehide', 'pageshow'] as const)(
    '%s передаёт persisted и актуальный обработчик без переподписки в StrictMode',
    async (type) => {
        const added = vi.spyOn(globalThis, 'addEventListener')
        const removed = vi.spyOn(globalThis, 'removeEventListener')
        const first = vi.fn<(event: PageTransitionEvent) => void>()
        const latest = vi.fn<(event: PageTransitionEvent) => void>()
        const view = (listener: typeof first) => (
            <StrictMode>
                <Consumer type={type} listener={listener} />
            </StrictMode>
        )
        const screen = await render(view(first))
        const subscriptions = added.mock.calls.filter(([name]) => name === type)

        globalThis.dispatchEvent(new PageTransitionEvent(type))
        globalThis.dispatchEvent(new PageTransitionEvent(type, { persisted: true }))
        globalThis.dispatchEvent(
            new PageTransitionEvent(type === 'pagehide' ? 'pageshow' : 'pagehide'),
        )
        expect(first.mock.calls.map(([event]) => event.persisted)).toStrictEqual([false, true])

        await screen.rerender(view(latest))
        globalThis.dispatchEvent(new PageTransitionEvent(type, { persisted: true }))
        expect(latest).toHaveBeenCalledTimes(1)
        expect(first).toHaveBeenCalledTimes(2)
        expect(added.mock.calls.filter(([name]) => name === type)).toHaveLength(
            subscriptions.length,
        )

        await screen.unmount()

        for (const [name, listener] of subscriptions) {
            expect(removed).toHaveBeenCalledWith(name, listener)
        }

        globalThis.dispatchEvent(new PageTransitionEvent(type, { persisted: true }))
        expect(latest).toHaveBeenCalledTimes(1)
    },
)

it('смена типа события удаляет прежнюю подписку', async () => {
    const listener = vi.fn()
    const screen = await render(<Consumer type="pagehide" listener={listener} />)
    await screen.rerender(<Consumer type="pageshow" listener={listener} />)
    globalThis.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true }))
    expect(listener).not.toHaveBeenCalled()
    globalThis.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }))
    expect(listener).toHaveBeenCalledTimes(1)
})

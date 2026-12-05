import type { ReactNode } from 'react'

import { expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { SiteHeader } from '#/components/eventhub/site-header'
import { SiteFooter } from '#/components/eventhub/site-footer'
import { getMessages } from '#/i18n/messages'
import EventError from '@/[locale]/(public)/events/[id]/_components/event-error'
import { SiteHeader as BaselineHeader } from '~/.typography-shell-4-1/site-header'
import { SiteFooter as BaselineFooter } from '~/.typography-shell-4-1/site-footer'
import BaselineEventError from '~/.typography-shell-4-1/event-error'

vi.mock('#/i18n/actions', () => ({ setLocale: vi.fn() }))

it('независимые снимки event500 RU dark 390 внутри каждой версии', async () => {
    sessionStorage.clear()
    vi.mocked(fetch).mockImplementation(async () => new Response(null, { status: 401 }))
    await page.viewport(390, 1200)
    document.documentElement.dataset.theme = 'dark'
    document.documentElement.lang = 'ru'
    const labels = getMessages('ru')
    const props = { cabinet: labels.notFound.cabinet, id: '42', labels: labels.error, locale: 'ru' as const, requestId: 'baseline-request-42' }
    const shell = (children: ReactNode, baseline: boolean) => (
        <div className="relative flex min-h-dvh w-full flex-col bg-background" data-testid="png-control">
            {baseline ? <BaselineHeader locale="ru" /> : <SiteHeader locale="ru" />}
            <main className="min-w-0 flex-1">{children}</main>
            {baseline ? <BaselineFooter locale="ru" /> : <SiteFooter locale="ru" />}
        </div>
    )
    const captures: { variant: string; round: number; frame: number; image: string | undefined }[] = []
    for (let round = 0; round < 4; round++) {
        for (const baseline of [true, false]) {
            const variant = baseline ? 'baseline' : 'current'
            const screen = await render(shell(baseline ? <BaselineEventError {...props} /> : <EventError {...props} />, baseline))
            await document.fonts.ready
            await page.getByRole('contentinfo').hover()
            for (let frame = 0; frame < 2; frame++) {
                await new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())))
                expect(document.documentElement.dataset.theme).toBe('dark')
                expect(document.documentElement.lang).toBe('ru')
                expect(innerWidth).toBe(390)
                const card = document.querySelector('main [data-slot="card"]')!
                const style = getComputedStyle(card)
                const box = card.getBoundingClientRect()
                const stem = `${variant}-${round}-${frame}`
                const image = await page.getByTestId('png-control').screenshot({ base64: true, animations: 'disabled', path: `/home/alex/git_repo/product-test/frontend/test-results/typography-4.2-png-control/${stem}.png` })
                console.info('PNG_CONTROL', JSON.stringify({ stem, variant, round, frame, theme: document.documentElement.dataset.theme, locale: document.documentElement.lang, width: innerWidth, fonts: document.fonts.status, card: { x: box.x, y: box.y, width: box.width, height: box.height, radius: style.borderRadius, border: style.border, padding: style.padding, shadow: style.boxShadow, background: style.backgroundColor, overflow: style.overflow } }))
                captures.push({ variant, round, frame, image: image.base64 })
            }
            await screen.unmount()
        }
    }
    console.info('PNG_EQUALITY', JSON.stringify(captures.map((a) => ({ stem: `${a.variant}-${a.round}-${a.frame}`, equal: captures.map((b) => a.image === b.image) }))))
    delete document.documentElement.dataset.theme
})

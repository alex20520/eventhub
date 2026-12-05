import type { ReactNode } from 'react'

import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { NotFoundScreen } from '#/components/eventhub/not-found-screen'
import PageLoading from '#/components/eventhub/page-loading'
import { ServiceErrorScreen } from '#/components/eventhub/service-error-screen'
import { SiteFooter } from '#/components/eventhub/site-footer'
import { SiteHeader } from '#/components/eventhub/site-header'
import { getMessages } from '#/i18n/messages'
import { nextNavigationMock } from '#/tests/mocks/next-navigation'
import { EventSystemState } from '@/[locale]/(public)/events/[id]/_components/event-system-state'

vi.mock('#/i18n/actions', () => ({ setLocale: vi.fn() }))

afterEach(() => {
    delete document.documentElement.dataset.theme
    sessionStorage.clear()
})

function typography(element: Element) {
    const style = getComputedStyle(element)
    return {
        family: style.fontFamily,
        size: style.fontSize,
        leading: style.lineHeight,
        weight: style.fontWeight,
    }
}

const manrope = 'Manrope, "Trebuchet MS", sans-serif'
const label = { family: manrope, size: '14px', leading: '20px', weight: '700' }
const widths = [320, 390, 768, 1440, 1920]
const cases = (['ru', 'en'] as const).flatMap((locale) =>
    (['light', 'dark'] as const).flatMap((theme) =>
        widths.map((width) => ({ locale, theme, width })),
    ),
)

function expectLoadingFits(width: number) {
    const skeletons = document.querySelectorAll('[data-slot="skeleton"]')
    expect(skeletons).toHaveLength(3)
    expect(skeletons[1]?.getBoundingClientRect().height).toBe(20)

    for (const skeleton of skeletons) {
        const box = skeleton.getBoundingClientRect()
        expect(box.x).toBeGreaterThanOrEqual(0)
        expect(box.right).toBeLessThanOrEqual(width)
    }
}

async function expectSignInHeight(header: Element, width: number, height: number) {
    await expect
        .poll(() => header.querySelector('a[href$="/auth"]')?.getBoundingClientRect().height)
        .toBe(width >= 901 ? height : 0)
}

function expectLegacyShell(
    header: Element,
    language: Element,
    item: Element,
    footer: Element,
    width: number,
    locale: string,
) {
    // Метрики сняты в Chromium до миграции оболочки на тех же пяти ширинах.
    const languageWidths: Record<number, number> = { 320: 29, 390: 31, 768: 34, 1440: 34, 1920: 34 }
    const desktopItemWidth = locale === 'ru' ? 72 : 73
    expect(typography(language)).toStrictEqual({
        ...label,
        size: '12px',
        leading: '16px',
        weight: '800',
    })
    expect(language.getBoundingClientRect().width).toBe(languageWidths[width])
    expect(language.getBoundingClientRect().height).toBe(width < 768 ? 30 : 32)
    expect(typography(item)).toStrictEqual({ ...label, weight: '600' })
    expect(item.getBoundingClientRect().height).toBe(width < 901 ? 36 : 40)
    expect(item.getBoundingClientRect().width).toBe(width < 901 ? 150 : desktopItemWidth)
    expect(header.getBoundingClientRect().height).toBe(width < 768 ? 65 : 77)
    expect(footer.getBoundingClientRect().height).toBe(width < 768 ? 141 : 85)
}

it.each(cases)(
    'проверяет оболочку и контекст 404/500: $locale $theme $width',
    async ({ locale, theme, width }) => {
        document.documentElement.dataset.theme = theme
        sessionStorage.clear()
        nextNavigationMock.pathname = `/${locale}`
        vi.mocked(fetch).mockImplementation(async () => new Response(null, { status: 401 }))
        await page.viewport(width, 844)
        const shell = (children: ReactNode) => (
            <>
                <SiteHeader locale={locale} />
                <main>{children}</main>
                <SiteFooter locale={locale} />
            </>
        )
        const view = await render(shell(<PageLoading />))
        await document.fonts.ready
        const labels = getMessages(locale).shell
        const language = view.getByRole('button', { name: 'RU, Русский' })
        const footer = view.getByRole('contentinfo')
        expect(typography(language.element())).toStrictEqual(label)
        expect(typography(footer.element())).toStrictEqual({ ...label, weight: '400' })
        const padding = width < 768 ? '24px' : '32px'
        expect(getComputedStyle(footer.element()).paddingTop).toBe(padding)
        expect(getComputedStyle(footer.element()).paddingBottom).toBe(padding)
        expectLoadingFits(width)

        await expectSignInHeight(view.getByRole('banner').element(), width, 40)

        if (width < 901) {
            await view.getByRole('button', { name: labels.menu, exact: true }).click()
        }

        const item =
            width < 901
                ? page.getByRole('menuitem').first()
                : view.getByRole('navigation').getByRole('link').first()
        expect(typography(item.element())).toStrictEqual(label)
        expect(item.element().getBoundingClientRect().height).toBe(width < 901 ? 44 : 40)

        const errors = [
            <NotFoundScreen key="not-found" locale={locale} />,
            <ServiceErrorScreen key="service-error" locale={locale} />,
            ...([404, 500] as const).map((code) => (
                <EventSystemState key={code} code={code} title="Error" actions={null}>
                    <p>Error details</p>
                </EventSystemState>
            )),
        ]

        for (const error of errors) {
            await view.rerender(shell(error))
            expectLegacyShell(
                view.getByRole('banner').element(),
                language.element(),
                item.element(),
                footer.element(),
                width,
                locale,
            )
            await expectSignInHeight(view.getByRole('banner').element(), width, 42)
        }

        await view.rerender(shell(<PageLoading />))
        expect(typography(language.element())).toStrictEqual(label)
        expect(typography(item.element())).toStrictEqual(label)

        for (const hidden of [
            <NotFoundScreen key="hidden-self" locale={locale} />,
            <div key="hidden-parent" style={{ display: 'none' }}>
                <NotFoundScreen locale={locale} />
            </div>,
        ]) {
            await view.rerender(shell(<div hidden>{hidden}</div>))
            expect(typography(language.element())).toStrictEqual(label)
            expect(typography(item.element())).toStrictEqual(label)
        }

        await view.rerender(
            shell(
                <div style={{ display: 'none' }}>
                    <NotFoundScreen locale={locale} />
                </div>,
            ),
        )
        expect(typography(language.element())).toStrictEqual(label)
        expect(typography(item.element())).toStrictEqual(label)
        expect(document.documentElement.scrollWidth).toBe(width)
    },
)

it.each(['ru', 'en'] as const)(
    'управляет языком, темой и мобильным меню с клавиатуры: %s',
    async (locale) => {
        sessionStorage.clear()
        document.documentElement.dataset.theme = 'light'
        vi.mocked(fetch).mockImplementation(async () => new Response(null, { status: 401 }))
        await page.viewport(320, 740)
        const labels = getMessages(locale).shell
        const view = await render(<SiteHeader locale={locale} />)
        const language = view.getByRole('button', { name: 'RU, Русский' })
        language.element().focus()
        await userEvent.keyboard('{Tab}')
        await expect.element(view.getByRole('button', { name: 'EN, English' })).toHaveFocus()
        await userEvent.keyboard('{Tab}{Enter}')
        await expect.element(view.getByRole('button', { name: labels.themeToLight })).toHaveFocus()
        expect(document.documentElement.dataset.theme).toBe('dark')
        await userEvent.keyboard('{Tab}{ArrowDown}')
        const items = page.getByRole('menuitem')
        await expect.element(items.nth(0)).toHaveFocus()
        await userEvent.keyboard('{ArrowDown}')
        await expect.element(items.nth(1)).toHaveFocus()
        await userEvent.keyboard('{Escape}')
        const trigger = view.getByRole('button', { name: labels.menu, exact: true })
        await expect.element(trigger).toHaveFocus()
        await expect.element(page.getByRole('menu')).not.toBeInTheDocument()
        await userEvent.keyboard('{Enter}')
        await expect.element(items.nth(0)).toHaveFocus()
        await userEvent.keyboard('{Tab}')
        await expect.element(page.getByRole('menu')).not.toBeInTheDocument()
    },
)

it.each(['ru', 'en'] as const)(
    'управляет меню аккаунта на десктопе с клавиатуры: %s',
    async (locale) => {
        sessionStorage.clear()
        vi.mocked(fetch).mockImplementation(async () =>
            Response.json({
                user: {
                    id: '019b1000-0000-7000-8000-000000000001',
                    email: 'person@example.test',
                    roles: [],
                },
            }),
        )
        await page.viewport(1440, 900)
        const labels = getMessages(locale)
        const view = await render(<SiteHeader locale={locale} />)
        const trigger = view.getByRole('button', { name: labels.shell.accountMenu })
        await expect.element(trigger).toBeVisible()
        trigger.element().focus()
        await userEvent.keyboard('{ArrowDown}')
        await expect
            .element(page.getByRole('menuitem', { name: labels.auth.signOut }))
            .toHaveFocus()
        await userEvent.keyboard('{Escape}')
        await expect.element(trigger).toHaveFocus()
        await userEvent.keyboard('{Enter}')
        await expect
            .element(page.getByRole('menuitem', { name: labels.auth.signOut }))
            .toHaveFocus()
        await userEvent.keyboard('{Tab}')
        await expect.element(page.getByRole('menu')).not.toBeInTheDocument()
    },
)

import { Button, buttonVariants } from '@repo/core/button'
import { Card, CardContent, CardFooter, CardHeader } from '@repo/core/card'
import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

afterEach(() => {
    delete document.documentElement.dataset.theme
})

const cases = (['ru', 'en'] as const).flatMap((locale) =>
    ['light', 'dark'].flatMap((theme) =>
        [320, 390, 768, 1440, 1920].map((width) => ({ locale, theme, width })),
    ),
)

it.each(cases)(
    '4.3 длинное доступное действие и карточка $locale $theme $width',
    async ({ locale, theme, width }) => {
        document.documentElement.dataset.theme = theme
        const label =
            locale === 'ru'
                ? 'Подтвердить регистрацию всех участников группы и перейти к оплате'
                : 'Confirm registration for every participant in the group and proceed to payment'

        await page.viewport(width, 1200)
        const screen = await render(
            <div className="grid w-56 max-w-full gap-6">
                {(['default', 'sm'] as const).map((size) => (
                    <Card key={size} size={size}>
                        <CardHeader className="border-b">{label}</CardHeader>
                        <CardContent>{label.repeat(4)}</CardContent>
                        <CardFooter className="grid gap-3 border-t">
                            <Button data-probe="enabled" size={size}>
                                {label}
                            </Button>
                            <Button data-probe="loading" size={size} loading>
                                {label}
                            </Button>
                            <a
                                data-probe="link"
                                href="#continue"
                                className={buttonVariants({ size })}
                            >
                                {label}
                            </a>
                        </CardFooter>
                    </Card>
                ))}
            </div>,
        )

        for (const card of screen.container.querySelectorAll<HTMLElement>('[data-slot=card]')) {
            const spacing = card.dataset.size === 'sm' ? '16px' : '24px'
            expect(getComputedStyle(card).paddingTop).toBe(spacing)
            expect(getComputedStyle(card).paddingBottom).toBe(spacing)
            expect(getComputedStyle(card).rowGap).toBe(spacing)

            for (const section of card.children) {
                expect(getComputedStyle(section).paddingLeft).toBe(spacing)
                expect(getComputedStyle(section).paddingRight).toBe(spacing)
            }

            for (const action of card.querySelectorAll<HTMLElement>('[data-probe]')) {
                const rect = action.getBoundingClientRect()
                expect(rect.height).toBeGreaterThan(48)
                expect(rect.right).toBeLessThanOrEqual(width)
                expect(action.scrollWidth).toBeLessThanOrEqual(action.clientWidth)
                expect(action.scrollHeight).toBeLessThanOrEqual(action.clientHeight)
            }

            for (const action of card.querySelectorAll<HTMLButtonElement>('[data-probe=loading]')) {
                expect(action.disabled).toBe(true)
            }

            for (const action of card.querySelectorAll<HTMLElement>(
                '[data-probe=enabled],[data-probe=link]',
            )) {
                action.focus()
                await userEvent.keyboard('{Tab}')
                await userEvent.keyboard('{Shift>}{Tab}{/Shift}')
                expect(document.activeElement).toBe(action)
            }

            console.warn(
                JSON.stringify({
                    locale,
                    theme,
                    width,
                    size: card.dataset.size,
                    cardHeight: card.getBoundingClientRect().height,
                    heights: [...card.querySelectorAll('[data-probe]')].map(
                        (e) => e.getBoundingClientRect().height,
                    ),
                }),
            )
        }

        await screen.unmount()
    },
)

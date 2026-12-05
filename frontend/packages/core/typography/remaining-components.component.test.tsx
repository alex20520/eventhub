import { Tabs, TabsContent, TabsList, TabsTrigger } from '@repo/core/tabs'
import { Tooltip, TooltipContent, TooltipTrigger } from '@repo/core/tooltip'
import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page, userEvent } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { nextRouterMock } from '#/tests/mocks/next-navigation'
import { CabinetPeriodNavigation } from '@/[locale]/(private)/cabinet/_components/cabinet-list-navigation'

afterEach(() => {
    delete document.documentElement.dataset.theme
})

function expectText(element: Element, weight: number) {
    const style = getComputedStyle(element)
    expect(style.fontFamily).toContain('Manrope')
    expect(style.fontSize).toBe('14px')
    expect(style.lineHeight).toBe('20px')
    expect(style.fontWeight).toBe(String(weight))
}

it.each([320, 390, 768, 1440, 1920])(
    'согласует типографику и отступы вкладок и портальной подсказки на %i px',
    async (width) => {
        await page.viewport(width, 1200)

        for (const locale of ['ru', 'en'] as const) {
            const labels = getMessages(locale).cabinet
            const longText =
                locale === 'ru'
                    ? `Подробная информация ${'ОченьДлинноеЗначение'.repeat(12)}`
                    : `Additional information ${'VeryLongValue'.repeat(12)}`
            const screen = await render(
                <>
                    <Tabs defaultValue="example">
                        <TabsList aria-label="Пример / Example">
                            <TabsTrigger value="example">Пример / Example</TabsTrigger>
                        </TabsList>
                        <TabsContent value="example">Содержимое / Content</TabsContent>
                    </Tabs>
                    <CabinetPeriodNavigation locale={locale} period="current">
                        Список / List
                    </CabinetPeriodNavigation>
                    <Tooltip defaultOpen>
                        <TooltipTrigger>Подсказка / Tooltip</TooltipTrigger>
                        <TooltipContent>{longText}</TooltipContent>
                    </Tooltip>
                </>,
            )
            const tooltip = screen.getByRole('tooltip')
            await expect.element(tooltip).toBeVisible()

            for (const theme of ['light', 'dark']) {
                document.documentElement.dataset.theme = theme

                for (const tab of screen.getByRole('tab').elements()) {
                    expectText(tab, 700)
                    const style = getComputedStyle(tab)
                    expect(style.paddingInlineStart).toBe('16px')
                    expect(style.paddingInlineEnd).toBe('16px')
                    expect(style.paddingTop).toBe('8px')
                    expect(style.paddingBottom).toBe('8px')
                    expect(tab.getBoundingClientRect().height).toBe(40)
                }

                for (const list of screen.getByRole('tablist').elements()) {
                    expect(getComputedStyle(list).padding).toBe('4px')
                }

                expectText(screen.getByText('Содержимое / Content').element(), 400)
                expectText(screen.getByText('Список / List').element(), 400)
                expectText(tooltip.element(), 400)
                const tooltipStyle = getComputedStyle(tooltip.element())
                expect(tooltipStyle.padding).toBe('6px 12px')
                expect(tooltip.element().scrollWidth).toBeLessThanOrEqual(
                    tooltip.element().clientWidth,
                )
                const { left, right } = tooltip.element().getBoundingClientRect()
                expect(left).toBeGreaterThanOrEqual(0)
                expect(right).toBeLessThanOrEqual(width)
                expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
                expect(
                    screen
                        .getByRole('tablist', { name: labels.periodNavigation })
                        .element()
                        .getBoundingClientRect().height,
                ).toBe(50)
            }

            await screen.unmount()
        }
    },
)

it.each(['ru', 'en'] as const)(
    'сохраняет выбор периода кабинета клавиатурой для %s',
    async (locale) => {
        const labels = getMessages(locale).cabinet
        const screen = await render(
            <CabinetPeriodNavigation locale={locale} period="current">
                Список / List
            </CabinetPeriodNavigation>,
        )
        screen.getByRole('tab', { name: labels.periods.current }).element().focus()
        await userEvent.keyboard('{ArrowRight}')
        await expect
            .poll(() => document.activeElement)
            .toBe(screen.getByRole('tab', { name: labels.periods.past }).element())
        expect(nextRouterMock.push).not.toHaveBeenCalled()
        await userEvent.keyboard('{Enter}')
        expect(nextRouterMock.push).toHaveBeenCalledWith(`/${locale}/cabinet?period=past`, {
            scroll: false,
        })
    },
)

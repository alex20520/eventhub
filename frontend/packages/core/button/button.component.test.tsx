import { expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { userEvent } from 'vitest/browser'

import { Button } from './button'

it('сохраняет ширину и название во время загрузки и блокирует повторное действие', async () => {
    const onClick = vi.fn()
    const screen = await render(<Button onClick={onClick}>Записаться</Button>)
    const button = screen.getByRole('button', { name: 'Записаться' })
    await document.fonts.ready
    const { width } = button.element().getBoundingClientRect()

    await button.click()
    expect(onClick).toHaveBeenCalledTimes(1)

    await screen.rerender(
        <Button loading onClick={onClick}>
            Записаться
        </Button>,
    )
    await expect.element(button).toBeDisabled()
    await expect.element(button).toHaveAttribute('aria-busy', 'true')
    expect(button.element().getBoundingClientRect().width).toBe(width)
})

it('показывает кольцо фокуса при клавиатурном обходе', async () => {
    const screen = await render(<Button>Записаться</Button>)
    const button = screen.getByRole('button', { name: 'Записаться' })

    await userEvent.tab()

    await expect.element(button).toHaveFocus()
    const style = getComputedStyle(button.element())
    expect(style.outlineStyle).toBe('solid')
    expect(style.outlineWidth).toBe('3px')
    expect(style.outlineOffset).toBe('3px')
})

it('применяет destructive hover только к доступной ghost-кнопке', async () => {
    const screen = await render(
        <>
            <Button variant="destructive-ghost">Отменить</Button>
            <Button variant="destructive-ghost" disabled>
                Недоступно
            </Button>
        </>,
    )
    const enabled = screen.getByRole('button', { name: 'Отменить' })
    const disabled = screen.getByRole('button', { name: 'Недоступно' })
    const initialBackground = getComputedStyle(enabled.element()).backgroundColor
    const disabledBackground = getComputedStyle(disabled.element()).backgroundColor

    await enabled.hover()
    await expect
        .poll(() => getComputedStyle(enabled.element()).backgroundColor)
        .not.toBe(initialBackground)
    await disabled.hover()
    expect(getComputedStyle(disabled.element()).backgroundColor).toBe(disabledBackground)
})

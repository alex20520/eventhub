import { Button } from '@repo/core/button'
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
    FieldLegend,
    FieldSet,
} from '@repo/core/field'
import { Input } from '@repo/core/input'
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@repo/core/select'
import { Textarea } from '@repo/core/textarea'
import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

afterEach(() => {
    delete document.documentElement.dataset.theme
})

function FormExample() {
    return (
        <FieldSet>
            <FieldLegend>Участник / Participant</FieldLegend>
            <Field>
                <FieldLabel htmlFor="participant-email">Email</FieldLabel>
                <Input
                    id="participant-email"
                    aria-describedby="email-help email-error"
                    aria-invalid
                />
                <FieldDescription id="email-help">Адрес для билета / Ticket email</FieldDescription>
                <FieldError id="email-error">Проверьте адрес / Check the email</FieldError>
            </Field>
            <Field>
                <FieldLabel htmlFor="participant-note">Комментарий / Comment</FieldLabel>
                <Textarea id="participant-note" disabled />
            </Field>
            <Button loading>Записаться / Register</Button>
            <Button disabled>Недоступно / Unavailable</Button>
            <Button size="xs">Повторить / Retry</Button>
        </FieldSet>
    )
}

function expectText(element: Element, size: string, lineHeight: string, weight: string) {
    const style = getComputedStyle(element)
    expect(style.fontFamily).toContain('Manrope')
    expect(style.fontSize).toBe(size)
    expect(style.lineHeight).toBe(lineHeight)
    expect(style.fontWeight).toBe(weight)
}

it.each([320, 390, 768, 1440, 1920])(
    'сохраняет роли формы и мобильный размер ввода на %i px',
    async (width) => {
        await page.viewport(width, 1200)
        const screen = await render(<FormExample />)

        for (const theme of ['light', 'dark']) {
            document.documentElement.dataset.theme = theme
            expectText(screen.getByText('Email', { exact: true }).element(), '14px', '20px', '700')
            expectText(screen.getByText('Участник / Participant').element(), '14px', '20px', '700')
            expectText(
                screen.getByText('Адрес для билета / Ticket email').element(),
                '14px',
                '20px',
                '400',
            )
            expectText(screen.getByRole('alert').element(), '14px', '20px', '400')

            for (const name of ['Email', 'Комментарий / Comment']) {
                expectText(
                    screen.getByRole('textbox', { name }).element(),
                    width < 768 ? '16px' : '14px',
                    width < 768 ? '24px' : '20px',
                    '400',
                )
            }

            for (const name of [
                'Записаться / Register',
                'Недоступно / Unavailable',
                'Повторить / Retry',
            ]) {
                expectText(screen.getByRole('button', { name }).element(), '14px', '20px', '700')
            }

            await expect
                .element(screen.getByRole('button', { name: 'Записаться / Register' }))
                .toBeDisabled()
            await expect
                .element(screen.getByRole('button', { name: 'Записаться / Register' }))
                .toHaveAttribute('aria-busy', 'true')
            await expect
                .element(screen.getByRole('button', { name: 'Недоступно / Unavailable' }))
                .toBeDisabled()
            await expect
                .element(screen.getByRole('textbox', { name: 'Комментарий / Comment' }))
                .toBeDisabled()
            const errorStyle = getComputedStyle(screen.getByRole('alert').element())
            expect(errorStyle.color).not.toBe(
                getComputedStyle(screen.getByText('Email', { exact: true }).element()).color,
            )
        }
    },
)

it('сохраняет роль значения и вариантов селекта после открытия', async () => {
    const screen = await render(
        <Select items={[{ label: 'Очно / In person', value: 'offline' }]}>
            <SelectTrigger aria-label="Формат / Format">
                <SelectValue placeholder="Выберите / Select" />
            </SelectTrigger>
            <SelectContent>
                <SelectGroup>
                    <SelectLabel>Формат / Format</SelectLabel>
                    <SelectItem value="offline">Очно / In person</SelectItem>
                </SelectGroup>
            </SelectContent>
        </Select>,
    )
    const trigger = screen.getByRole('combobox')
    expectText(trigger.element(), '14px', '20px', '400')
    await trigger.click()
    expectText(screen.getByRole('option').element(), '14px', '20px', '400')
    expectText(screen.getByText('Формат / Format').element(), '14px', '20px', '700')
    await screen.getByRole('option').click()
    await expect.element(trigger).toMatchTextContent('Очно / In person')
    expectText(trigger.getByText('Очно / In person').element(), '14px', '20px', '400')
})

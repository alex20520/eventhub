import { Button, buttonVariants } from '@repo/core/button'
import { Card, CardContent, CardFooter, CardHeader } from '@repo/core/card'
import { Input } from '@repo/core/input'
import { Select, SelectTrigger, SelectValue } from '@repo/core/select'
import { selectControlVariants } from '@repo/core/select/variants'
import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import {
    RegistrationRecordDetails,
    RegistrationRecordHistory,
} from '#/components/eventhub/registration-record'
import { CabinetListEmpty } from '@/[locale]/(private)/cabinet/_components/cabinet-list-state'

afterEach(() => {
    delete document.documentElement.dataset.theme
})

it('передаёт числовой size в HTML-поле и сохраняет обычную высоту', async () => {
    const screen = await render(<Input size={32} aria-label="Email" />)
    const input = screen.getByRole('textbox', { name: 'Email' }).element()
    expect(input.getAttribute('size')).toBe('32')
    expect(input.getBoundingClientRect().height).toBe(48)
})

it.each([320, 390, 768, 1440, 1920])('согласует высоты контролов на %i px', async (width) => {
    await page.viewport(width, 1200)
    const screen = await render(
        <div className="grid gap-6">
            {(['default', 'sm'] as const).map((size) => (
                <div key={size} data-control-size={size} className="grid gap-2">
                    <Button size={size}>Записаться / Register</Button>
                    <a href="#next" className={buttonVariants({ size })}>
                        Продолжить / Continue
                    </a>
                    <Input size={size} aria-label={`Email ${size}`} />
                    <select
                        className={selectControlVariants({ size })}
                        aria-label={`Город / City ${size}`}
                    >
                        <option>Москва / Moscow</option>
                    </select>
                    <Select>
                        <SelectTrigger size={size} aria-label={`Формат / Format ${size}`}>
                            <SelectValue placeholder="Очно / In person" />
                        </SelectTrigger>
                    </Select>
                </div>
            ))}
        </div>,
    )

    for (const theme of ['light', 'dark']) {
        document.documentElement.dataset.theme = theme

        for (const row of screen.container.querySelectorAll<HTMLElement>('[data-control-size]')) {
            const heights = [
                ...row.querySelectorAll(
                    '[data-slot="button"], a, [data-slot="input"], select, [data-slot="select-trigger"]',
                ),
            ].map((element) => element.getBoundingClientRect().height)
            expect(new Set(heights).size).toBe(1)
            expect(heights[0]).toBe(row.dataset.controlSize === 'sm' ? 40 : 48)
            const input = row.querySelector('input')!
            expect(getComputedStyle(input).fontSize).toBe(width < 768 ? '16px' : '14px')
        }
    }
})

it.each([320, 390, 768, 1440, 1920])(
    'переносит длинные действия без обрезки на %i px',
    async (width) => {
        await page.viewport(width, 1200)

        for (const label of [
            'Подтвердить регистрацию всех участников группы и перейти к оплате',
            'Confirm registration for every participant in the group and proceed to payment',
        ]) {
            const screen = await render(
                <div className="grid w-56 max-w-full gap-6">
                    {(['default', 'sm'] as const).map((size) => (
                        <Button key={size} size={size} loading>
                            {label}
                        </Button>
                    ))}
                </div>,
            )

            for (const button of screen.container.querySelectorAll('button')) {
                const rect = button.getBoundingClientRect()
                expect(rect.height).toBeGreaterThan(48)
                expect(button.scrollWidth).toBeLessThanOrEqual(button.clientWidth)
                expect(button.scrollHeight).toBeLessThanOrEqual(button.clientHeight)
                expect(rect.right).toBeLessThanOrEqual(width)
                expect(button.disabled).toBe(true)
            }

            await screen.unmount()
        }
    },
)

it.each([390, 1440])(
    'сохраняет отступы секций карточек при разном контенте на %i px',
    async (width) => {
        await page.viewport(width, 1200)
        const screen = await render(
            <div className="grid max-w-md gap-6">
                {(['default', 'sm'] as const).flatMap((size) =>
                    [
                        'Коротко / Short',
                        'Длинное описание мероприятия для всех участников. A long event description for every participant. '.repeat(
                            5,
                        ),
                    ].map((text) => (
                        <Card key={`${size}-${text}`} size={size}>
                            <CardHeader className="border-b">Заголовок / Title</CardHeader>
                            <CardContent>{text}</CardContent>
                            <CardFooter className="border-t">Действие / Action</CardFooter>
                        </Card>
                    )),
                )}
            </div>,
        )

        for (const theme of ['light', 'dark']) {
            document.documentElement.dataset.theme = theme

            for (const card of screen.container.querySelectorAll<HTMLElement>(
                '[data-slot="card"]',
            )) {
                const spacing = card.dataset.size === 'sm' ? '16px' : '24px'
                const style = getComputedStyle(card)
                expect(style.paddingTop).toBe(spacing)
                expect(style.paddingBottom).toBe(spacing)
                expect(style.rowGap).toBe(spacing)

                for (const section of card.children) {
                    const sectionStyle = getComputedStyle(section)
                    expect(sectionStyle.paddingLeft).toBe(spacing)
                    expect(sectionStyle.paddingRight).toBe(spacing)
                }

                expect(getComputedStyle(card.children[0]!).paddingBottom).toBe(spacing)
                expect(getComputedStyle(card.children[2]!).paddingTop).toBe(spacing)
            }
        }
    },
)

it.each([390, 1440])(
    'использует библиотечные отступы в карточках кабинета и деталей на %i px',
    async (width) => {
        await page.viewport(width, 1200)
        const screen = await render(
            <div className="grid gap-6">
                <CabinetListEmpty locale="en" period="current" />
                <RegistrationRecordDetails
                    title="Детали / Details"
                    fields={[{ label: 'Имя / Name', value: 'Участник / Participant' }]}
                />
                <RegistrationRecordHistory title="История / History" facts={[]} />
            </div>,
        )

        for (const card of screen.container.querySelectorAll('[data-slot="card"]')) {
            const content = card.querySelector('[data-slot="card-content"]')!
            expect(getComputedStyle(card).paddingTop).toBe('24px')
            expect(getComputedStyle(card).paddingBottom).toBe('24px')
            expect(getComputedStyle(content).paddingLeft).toBe('24px')
            expect(getComputedStyle(content).paddingRight).toBe('24px')
            expect(getComputedStyle(content).rowGap).toBe('24px')
        }
    },
)

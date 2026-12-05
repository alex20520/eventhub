import { Badge } from '@repo/core/badge'
import { Breadcrumb, BreadcrumbItem, BreadcrumbList, BreadcrumbPage } from '@repo/core/breadcrumb'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@repo/core/card'
import {
    Combobox,
    ComboboxChip,
    ComboboxChips,
    ComboboxChipsInput,
    ComboboxContent,
    ComboboxItem,
    ComboboxList,
} from '@repo/core/combobox'
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@repo/core/dialog'
import { Menu } from '@repo/core/menu'
import { NumberedPagination } from '@repo/core/pagination'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@repo/core/table'
import { createToastManager, Toaster } from '@repo/core/toast'
import { afterEach, expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { NotFoundScreen } from '#/components/eventhub/not-found-screen'
import { Notice } from '#/components/eventhub/notice'
import { ServiceErrorScreen } from '#/components/eventhub/service-error-screen'

afterEach(() => {
    delete document.documentElement.dataset.theme
})

function expectText(element: Element, size: number, lineHeight: number, weight: number) {
    const style = getComputedStyle(element)
    expect(style.fontFamily).toContain('Manrope')
    expect(style.fontSize).toBe(`${size}px`)
    expect(style.lineHeight).toBe(`${lineHeight}px`)
    expect(style.fontWeight).toBe(String(weight))
}

it.each([320, 390, 768, 1440, 1920])(
    'сохраняет размеры вложенных общих компонентов на %i px в обеих темах',
    async (width) => {
        await page.viewport(width, 1200)
        const screen = await render(
            <div>
                <Card>
                    <CardHeader>
                        <CardTitle>Карточка / Card</CardTitle>
                        <CardDescription>Описание / Description</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Badge>
                            <span>Готово / Ready</span>
                        </Badge>
                    </CardContent>
                </Card>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>Статус / Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow>
                            <TableCell>
                                <span>Участник / Participant</span>
                                <Badge>
                                    <span>Оплачено / Paid</span>
                                </Badge>
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
                <Notice title="Внимание / Attention">Сообщение / Message</Notice>
                <Breadcrumb>
                    <BreadcrumbList>
                        <BreadcrumbItem>
                            <BreadcrumbPage>Главная / Home</BreadcrumbPage>
                        </BreadcrumbItem>
                    </BreadcrumbList>
                </Breadcrumb>
                <NumberedPagination
                    page={2}
                    totalPages={3}
                    label="Страницы / Pages"
                    nextLabel="Next"
                    previousLabel="Previous"
                    hrefForPage={(value) => `?page=${value}`}
                    pageLabel={(value) => `Page ${value}`}
                />
            </div>,
        )

        for (const theme of ['light', 'dark']) {
            document.documentElement.dataset.theme = theme
            expectText(screen.getByText('Описание / Description').element(), 14, 20, 400)
            expectText(screen.getByText('Готово / Ready').element(), 14, 20, 700)
            expectText(screen.getByText('Участник / Participant').element(), 12, 18, 400)
            expectText(screen.getByText('Статус / Status').element(), 12, 18, 700)
            expectText(screen.getByText('Оплачено / Paid').element(), 12, 18, 700)
            expectText(screen.getByText('Внимание / Attention').element(), 14, 20, 700)
            expectText(screen.getByText('Сообщение / Message').element(), 14, 20, 400)
            expectText(screen.getByText('Главная / Home').element(), 14, 20, 400)
            expectText(screen.getByRole('link', { name: 'Page 2' }).element(), 14, 20, 700)
            const headingStyle = getComputedStyle(screen.getByText('Карточка / Card').element())
            expect(headingStyle.fontFamily).toContain('Prata')
            expect(headingStyle.fontSize).toBe(width < 768 ? '20px' : '22px')
            expect(headingStyle.fontWeight).toBe('400')
        }
    },
)

it.each([390, 1440])(
    'задаёт роли текста внутри портальных диалогов, меню и уведомлений на %i px',
    async (width) => {
        await page.viewport(width, 1200)
        const manager = createToastManager()
        const screen = await render(
            <>
                <Dialog defaultOpen>
                    <DialogContent>
                        <DialogTitle>Диалог / Dialog</DialogTitle>
                        <DialogDescription>Описание диалога / Dialog description</DialogDescription>
                        <Badge>
                            <span>Статус диалога / Dialog status</span>
                        </Badge>
                    </DialogContent>
                </Dialog>
                <Toaster toastManager={manager} timeout={0} />
            </>,
        )
        manager.add({ title: 'Уведомление / Notification', description: 'Подробности / Details' })
        await expect.element(screen.getByText('Уведомление / Notification')).toBeVisible()
        expectText(screen.getByText('Описание диалога / Dialog description').element(), 14, 20, 400)
        expectText(screen.getByText('Статус диалога / Dialog status').element(), 14, 20, 700)
        expectText(screen.getByText('Уведомление / Notification').element(), 14, 20, 700)
        expectText(screen.getByText('Подробности / Details').element(), 14, 20, 400)
        expect(getComputedStyle(screen.getByText('Диалог / Dialog').element()).fontSize).toBe(
            width < 768 ? '20px' : '22px',
        )
        await screen.unmount()
        const menu = await render(
            <Menu.Root defaultOpen>
                <Menu.Trigger>Меню / Menu</Menu.Trigger>
                <Menu.Portal>
                    <Menu.Positioner>
                        <Menu.Popup>
                            <Menu.Item>Действие / Action</Menu.Item>
                            <Menu.LinkItem href="#test">Переход / Link</Menu.LinkItem>
                        </Menu.Popup>
                    </Menu.Positioner>
                </Menu.Portal>
            </Menu.Root>,
        )
        expectText(menu.getByRole('menuitem', { name: 'Действие / Action' }).element(), 14, 20, 700)
        expectText(menu.getByRole('menuitem', { name: 'Переход / Link' }).element(), 14, 20, 700)
    },
)

it.each([390, 1440])('сохраняет роли вариантов и чипов фильтра на %i px', async (width) => {
    await page.viewport(width, 1200)
    const screen = await render(
        <Combobox
            defaultValue={['confirmed']}
            items={['confirmed', 'pending']}
            multiple
            defaultOpen
        >
            <ComboboxChips>
                <ComboboxChip removeLabel="Удалить / Remove">Подтверждено / Confirmed</ComboboxChip>
                <ComboboxChipsInput aria-label="Поиск статуса / Search status" />
            </ComboboxChips>
            <ComboboxContent>
                <ComboboxList>
                    {(value: string) => (
                        <ComboboxItem key={value} value={value}>
                            {value}
                        </ComboboxItem>
                    )}
                </ComboboxList>
            </ComboboxContent>
        </Combobox>,
    )

    for (const theme of ['light', 'dark']) {
        document.documentElement.dataset.theme = theme
        expectText(screen.getByText('Подтверждено / Confirmed').element(), 14, 20, 400)

        expect(screen.getByRole('option').elements()).toHaveLength(2)

        for (const option of screen.getByRole('option').elements()) {
            expectText(option, 14, 20, 400)
        }

        expectText(
            screen.getByRole('combobox').element(),
            width < 768 ? 16 : 14,
            width < 768 ? 24 : 20,
            400,
        )
    }
})

it.each([390, 1440])('сохраняет метрики карточек 404 и 500 на %i px', async (width) => {
    await page.viewport(width, 1200)

    for (const locale of ['ru', 'en'] as const) {
        for (const theme of ['light', 'dark']) {
            document.documentElement.dataset.theme = theme
            const screen = await render(
                <>
                    <NotFoundScreen locale={locale} />
                    <ServiceErrorScreen locale={locale} />
                </>,
            )
            const cards = screen.container.querySelectorAll<HTMLElement>('[data-slot="card"]')

            for (const card of cards) {
                const metrics = () =>
                    [card, ...card.querySelectorAll('*')].map((element) => {
                        const style = getComputedStyle(element)
                        const { height, width: elementWidth } = element.getBoundingClientRect()
                        return {
                            width: elementWidth,
                            height,
                            fontFamily: style.fontFamily,
                            fontSize: style.fontSize,
                            lineHeight: style.lineHeight,
                            fontWeight: style.fontWeight,
                            padding: style.padding,
                            gap: style.gap,
                        }
                    })
                const migrated = metrics()
                card.classList.remove('font-sans', 'text-sm/5', 'font-normal')
                card.classList.add('text-sm')
                expect(metrics()).toStrictEqual(migrated)
            }

            await screen.unmount()
        }
    }
})

import { NumberedPagination } from '@repo/core/pagination'
import { expect, it } from 'vitest'
import { render } from 'vitest-browser-react'
import { page as browserPage } from 'vitest/browser'

import { expectPaginationSpacing } from '#/tests/pagination-spacing'

it('задаёт единый отступ и не оставляет места для скрытой пагинации', async () => {
    const view = (totalPages: number) => (
        <div className="grid gap-6">
            <div data-results>
                <p>Результаты</p>
                <NumberedPagination
                    page={1}
                    totalPages={totalPages}
                    label="Страницы"
                    previousLabel="Назад"
                    nextLabel="Вперёд"
                    hrefForPage={(value) => `/results?page=${value}`}
                    pageLabel={(value) => `Страница ${value}`}
                    prefetch={false}
                />
            </div>
            <p>Следующий раздел</p>
        </div>
    )
    const screen = await render(view(2))
    await expectPaginationSpacing(screen.getByRole('navigation', { name: 'Страницы' }).element())

    for (const totalPages of [0, 1]) {
        await screen.rerender(view(totalPages))
        await expect.element(screen.getByRole('navigation')).not.toBeInTheDocument()
        const results = screen.container.querySelector('[data-results]')!
        expect(results.getBoundingClientRect().height).toBe(
            results.firstElementChild!.getBoundingClientRect().height,
        )
    }
})

it('показывает границы, текущую и соседние страницы большого списка', async () => {
    await browserPage.viewport(1440, 900)
    const screen = await render(
        <NumberedPagination
            page={50}
            totalPages={100}
            label="Страницы"
            previousLabel="Назад"
            nextLabel="Вперёд"
            hrefForPage={(page) => `/results?page=${page}`}
            pageLabel={(page) => `Страница ${page}`}
            prefetch={false}
        />,
    )
    expect(
        screen
            .getByText('…')
            .elements()
            .filter((element) => element.checkVisibility()),
    ).toHaveLength(2)
    expect(
        screen
            .getByRole('link')
            .elements()
            .map((link) => link.getAttribute('href')),
    ).toStrictEqual([49, 1, 49, 50, 51, 100, 51].map((page) => `/results?page=${page}`))
    await expect
        .element(screen.getByRole('link', { name: 'Страница 50' }))
        .toHaveAttribute('aria-current', 'page')
})

it.each([
    { page: 1, totalPages: 4, numbers: '1 2 3 4' },
    { page: 4, totalPages: 4, numbers: '1 2 3 4' },
    { page: 3, totalPages: 5, numbers: '1 … 4 5' },
    { page: 1, totalPages: 6, numbers: '1 2 … 6' },
    { page: 3, totalPages: 6, numbers: '1 2 3 … 6' },
    { page: 4, totalPages: 6, numbers: '1 … 5 6' },
    { page: 5, totalPages: 6, numbers: '1 … 5 6' },
    { page: 6, totalPages: 6, numbers: '1 … 5 6' },
    { page: 50, totalPages: 100, numbers: '1 … 50 … 100' },
])(
    'сокращает мобильный ряд: $page/$totalPages → $numbers',
    async ({ numbers, page, totalPages }) => {
        await browserPage.viewport(390, 844)
        const screen = await render(
            <NumberedPagination
                page={page}
                totalPages={totalPages}
                label="Страницы"
                previousLabel="Назад"
                nextLabel="Вперёд"
                hrefForPage={(value) => `/results?status=confirmed&page=${value}`}
                pageLabel={(value) => `Страница ${value} из ${totalPages}`}
                prefetch={false}
            />,
        )
        const items = [...screen.container.querySelectorAll('li')].filter(
            (item) =>
                item.checkVisibility() &&
                !item.classList.contains('sr-only') &&
                item.textContent !== '',
        )
        expect(items.map((item) => item.textContent).join(' ')).toBe(numbers)
        const current = [...screen.container.querySelectorAll('[aria-current="page"]')].filter(
            (element) => element.checkVisibility(),
        )
        expect(current).toHaveLength(1)
        expect(current[0]?.getAttribute('aria-label') ?? current[0]?.textContent).toBe(
            `Страница ${page} из ${totalPages}`,
        )

        for (const link of screen.getByRole('link').elements()) {
            expect(link.getAttribute('href')).toContain('status=confirmed&page=')
            expect(link.getAttribute('data-active') === 'true').toBe(
                link.textContent === String(page),
            )
        }

        const positions = items.map((item) => {
            const { height, top } = item.getBoundingClientRect()
            return top + height / 2
        })
        expect(Math.max(...positions) - Math.min(...positions)).toBeLessThan(1)
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(390)
    },
)

it('сохраняет ссылки стрелок и десктопный ряд для четвёртой из шести страниц', async () => {
    await browserPage.viewport(390, 844)
    const screen = await render(
        <NumberedPagination
            page={4}
            totalPages={6}
            label="Страницы"
            previousLabel="Назад"
            nextLabel="Вперёд"
            hrefForPage={(value) => `/results?status=confirmed&page=${value}`}
            pageLabel={(value) => `Страница ${value} из 6`}
            prefetch={false}
        />,
    )
    await expect
        .element(screen.getByRole('link', { name: 'Назад' }))
        .toHaveAttribute('href', '/results?status=confirmed&page=3')
    await expect.element(screen.getByRole('link', { name: 'Назад' })).toHaveAttribute('rel', 'prev')
    await expect
        .element(screen.getByRole('link', { name: 'Вперёд' }))
        .toHaveAttribute('href', '/results?status=confirmed&page=5')
    await expect
        .element(screen.getByRole('link', { name: 'Вперёд' }))
        .toHaveAttribute('rel', 'next')
    await browserPage.viewport(1440, 900)
    expect(
        screen
            .getByRole('link')
            .elements()
            .map((link) => link.getAttribute('href')),
    ).toStrictEqual([3, 1, 3, 4, 5, 6, 5].map((value) => `/results?status=confirmed&page=${value}`))
    await expect
        .element(screen.getByRole('link', { name: 'Страница 4 из 6' }))
        .toHaveAttribute('aria-current', 'page')
})

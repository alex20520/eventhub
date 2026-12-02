import { expect, it } from 'vitest'
import { render } from 'vitest-browser-react'

import { NumberedPagination } from './index'

it('показывает границы, текущую и соседние страницы большого списка', async () => {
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
    expect(screen.getByText('…').elements()).toHaveLength(2)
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

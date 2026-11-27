import { expect, test } from '@playwright/test'

test.describe('локализация каталога', () => {
    test('английские ссылки имеют приоритет над языком браузера и сохранённым выбором', async ({
        context,
        page,
    }) => {
        await page.setExtraHTTPHeaders({ 'Accept-Language': 'ru' })

        for (const path of ['/en/affiche', '/en/events/catalog-missing']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'en')
        }

        await context.addCookies([
            { name: 'eventhub_locale', value: 'ru', url: new URL(page.url()).origin },
        ])

        for (const path of ['/en/affiche', '/en/events/catalog-missing']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'en')
        }

        await expect(page.getByRole('navigation').first()).toContainText('Events')
    })

    test('ссылки без локали учитывают сохранённый выбор и язык браузера', async ({
        context,
        page,
    }) => {
        await page.setExtraHTTPHeaders({ 'Accept-Language': 'en' })

        for (const path of ['/', '/affiche', '/events/catalog-missing']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'en')
        }

        await context.addCookies([
            { name: 'eventhub_locale', value: 'ru', url: new URL(page.url()).origin },
        ])

        for (const path of ['/', '/affiche', '/events/catalog-missing', '/ru/affiche']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
        }
    })
})

test.describe('переключение языка в каталоге', () => {
    test('сохраняет идентификатор мероприятия и параметры подборки', async ({ page }) => {
        await page.goto('/ru/events/catalog-one?query=design&city=moscow&page=3')
        await page.getByRole('button', { name: 'EN, English' }).click()
        await expect(page).toHaveURL('/en/events/catalog-one?query=design&city=moscow&page=3')
        await expect(page.locator('html')).toHaveAttribute('lang', 'en')
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('English event')
        await expect(page.getByRole('heading', { name: 'About', exact: true })).toBeVisible()
        await page.getByRole('button', { name: 'RU, Русский' }).click()
        await expect(page).toHaveURL('/ru/events/catalog-one?query=design&city=moscow&page=3')
        await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
    })

    test('переводит пустую выдачу и ошибки, сохраняя параметры каталога', async ({ page }) => {
        await page.goto('/ru/affiche?query=empty&topic=design&page=2')
        await expect(page.getByRole('status')).toHaveText('Мероприятия не найдены')
        await page.getByRole('button', { name: 'EN, English' }).click()
        await expect(page).toHaveURL('/en/affiche?query=empty&topic=design&page=2')
        await expect(page.getByRole('status')).toHaveText('No events found')
        await expect(page.getByRole('link', { name: 'Clear filters' })).toBeVisible()
        await page.goto('/ru/events/catalog-error')
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            'Не удалось загрузить мероприятие',
        )
        await page.getByRole('button', { name: 'EN, English' }).click()
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Could not load the event')
        await expect(page.getByRole('button', { name: 'Retry', exact: true })).toBeVisible()
    })
})

test('экран загрузки мероприятия использует язык страницы при переходе', async ({ page }) => {
    await page.goto('/en/affiche?query=slow')
    await page.getByRole('link', { name: 'English event', exact: true }).click()
    await expect(page.getByRole('status')).toHaveText('Loading event…', { useInnerText: true })
    await expect(page.getByRole('heading', { name: 'English event', exact: true })).toBeVisible()
})

test.describe('публичная страница мероприятия', () => {
    for (const id of ['catalog-unpublished', 'catalog-private']) {
        test(`снятое мероприятие скрывает закрытые сведения и метаданные: ${id}`, async ({
            page,
        }) => {
            const response = await page.goto(`/en/events/${id}`)
            expect(response?.status()).toBe(200)
            await expect(page.getByRole('heading', { level: 1 })).toHaveText(
                'This event is no longer published',
            )
            await expect(page.locator('head meta[name="robots"]')).toHaveAttribute(
                'content',
                'noindex',
            )
            const html = await response?.text()
            expect(html).not.toContain('PRIVATE')
            expect(html).not.toContain('Conference hall')
            await expect(page.getByRole('button', { name: 'Register', exact: true })).toHaveCount(0)
        })
    }

    test('неизвестный идентификатор показывает потоковый экран ошибки с HTTP 200 и запретом индексирования', async ({
        page,
    }) => {
        const response = await page.goto('/en/events/catalog-missing')
        expect(response?.status()).toBe(200)
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Event not found')
        await expect(page.locator('head meta[name="robots"]')).toHaveAttribute('content', 'noindex')
    })

    test('сведения опубликованного мероприятия доступны на всех контрольных ширинах', async ({
        page,
    }) => {
        await page.goto('/en/events/catalog-one')

        for (const width of [320, 390, 768, 1440, 1920]) {
            await page.setViewportSize({ width, height: 900 })

            for (const name of ['English event', 'Programme', 'Speakers', 'Venue']) {
                await expect(page.getByRole('heading', { name, exact: true })).toBeVisible()
            }

            await expect(page.getByText('Программа без перевода', { exact: true })).toBeVisible()
            await expect(page.getByText('Биография без перевода', { exact: true })).toBeVisible()
            expect(
                await page.evaluate(
                    () => document.documentElement.scrollWidth <= window.innerWidth,
                ),
            ).toBe(true)
        }

        await expect(page.locator('head meta[name="robots"][content*="noindex"]')).toHaveCount(0)
    })
})

test('афиша использует адаптивную сетку карточек прототипа v3', async ({ page }) => {
    await page.goto('/en/affiche')

    for (const [width, columns] of [
        [320, 1],
        [390, 1],
        [768, 2],
        [1440, 3],
        [1920, 3],
    ] as const) {
        await page.setViewportSize({ width, height: 900 })
        const layout = await page.locator('main ul').evaluate((element) => ({
            columns: getComputedStyle(element).gridTemplateColumns.split(' ').length,
            overflows: document.documentElement.scrollWidth > window.innerWidth,
        }))
        expect(layout.columns).toBe(columns)
        expect(layout.overflows).toBe(false)
    }
})

test('программа мероприятия соответствует типографике и адаптивным строкам прототипа v3', async ({
    page,
}) => {
    await page.goto('/en/events/catalog-programme')
    await page.evaluate(async () => {
        document.documentElement.dataset.theme = 'light'
        await document.fonts.ready
    })
    const row = page.locator('[aria-labelledby="event-programme"] li').first()
    await expect(row).toBeVisible()

    for (const width of [320, 390, 768, 1440, 1920]) {
        await page.setViewportSize({ width, height: 900 })
        const styles = await row.evaluate((element) => {
            const time = getComputedStyle(element.querySelector('time')!)
            const title = getComputedStyle(element.querySelector('strong')!)
            const description = getComputedStyle(element.querySelector('p')!)
            const layout = getComputedStyle(element)
            return {
                time: {
                    family: time.fontFamily,
                    size: time.fontSize,
                    weight: time.fontWeight,
                    color: time.color,
                    lineHeight: time.lineHeight,
                },
                title: {
                    family: title.fontFamily,
                    size: title.fontSize,
                    weight: title.fontWeight,
                    color: title.color,
                    lineHeight: title.lineHeight,
                },
                description: {
                    family: description.fontFamily,
                    size: description.fontSize,
                    weight: description.fontWeight,
                    color: description.color,
                    lineHeight: description.lineHeight,
                },
                firstColumn: layout.gridTemplateColumns.split(' ')[0],
                gap: layout.columnGap,
                padding: layout.paddingTop,
                overflows: document.documentElement.scrollWidth > window.innerWidth,
            }
        })
        expect(styles.time).toStrictEqual({
            family: '"IBM Plex Mono", "Courier New", monospace',
            size: '14px',
            weight: '700',
            color: 'rgb(184, 60, 24)',
            lineHeight: '22.4px',
        })
        expect(styles.title).toStrictEqual({
            family: 'Manrope, "Trebuchet MS", sans-serif',
            size: '16px',
            weight: '700',
            color: 'rgb(32, 33, 29)',
            lineHeight: '25.6px',
        })
        expect(styles.description).toStrictEqual({
            family: 'Manrope, "Trebuchet MS", sans-serif',
            size: '14px',
            weight: '400',
            color: 'rgb(85, 87, 79)',
            lineHeight: '22.4px',
        })
        expect(styles.firstColumn).toBe(width < 768 ? '64px' : '88px')
        expect(styles.gap).toBe(width < 768 ? '12px' : '20px')
        expect(styles.padding).toBe('18px')
        expect(styles.overflows).toBe(false)
    }
})

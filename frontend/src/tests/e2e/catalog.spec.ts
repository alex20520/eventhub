import { expect, test } from '@playwright/test'

import { getMessages } from '#/i18n/messages'

test.describe('локализация каталога', () => {
    test('русские ссылки имеют приоритет над языком браузера и сохранённым выбором', async ({
        context,
        page,
    }) => {
        await page.setExtraHTTPHeaders({ 'Accept-Language': 'en' })

        for (const path of ['/ru', '/ru/events/catalog-missing']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
        }

        await context.addCookies([
            { name: 'eventhub_locale', value: 'en', url: new URL(page.url()).origin },
        ])

        for (const path of ['/ru', '/ru/events/catalog-missing']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
        }

        await expect(page.getByRole('navigation').first()).toContainText('Афиша')
    })

    test('ссылки без локали учитывают сохранённый выбор и язык браузера', async ({
        context,
        page,
    }) => {
        await page.setExtraHTTPHeaders({ 'Accept-Language': 'en' })
        const redirect = await page.request.get('/?query=empty&tag=one&tag=two', {
            headers: { 'accept-language': 'en' },
            maxRedirects: 0,
        })
        expect(redirect.status()).toBe(307)
        expect(new URL(redirect.headers().location!, redirect.url()).pathname).toBe('/en')
        expect(new URL(redirect.headers().location!, redirect.url()).search).toBe(
            '?query=empty&tag=one&tag=two',
        )

        for (const path of ['/', '/events/catalog-missing']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'en')
        }

        await context.addCookies([
            { name: 'eventhub_locale', value: 'ru', url: new URL(page.url()).origin },
        ])

        for (const path of ['/', '/events/catalog-missing', '/ru']) {
            await page.goto(path)
            await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
        }
    })
})

test.describe('переключение языка в каталоге', () => {
    test('сохраняет идентификатор мероприятия и параметры подборки', async ({ page }) => {
        await page.goto('/ru/events/catalog-one?query=design&city=moscow&page=3')
        await page.getByRole('button', { name: 'Включить тёмную тему' }).click()
        await page.getByRole('button', { name: 'EN, English' }).click()
        await expect(page).toHaveURL('/en/events/catalog-one?query=design&city=moscow&page=3')
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('English event', {
            timeout: 15_000,
        })
        await expect(page.locator('html')).toHaveAttribute('lang', 'en')
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
        await expect(page.getByRole('heading', { name: 'About', exact: true })).toBeVisible()
        await page.getByRole('button', { name: 'RU, Русский' }).click()
        await expect(page).toHaveURL('/ru/events/catalog-one?query=design&city=moscow&page=3')
        await expect(page.getByRole('heading', { level: 1 })).toHaveText('Русское событие', {
            timeout: 15_000,
        })
        await expect(page.locator('html')).toHaveAttribute('lang', 'ru')
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    })

    test('переводит пустую выдачу и ошибки, сохраняя параметры каталога', async ({ page }) => {
        await page.goto('/ru?query=empty&topic=design&page=2')
        await expect(page.getByRole('status')).toHaveText('Мероприятия не найдены')
        await page.getByRole('button', { name: 'EN, English' }).click()
        await expect(page).toHaveURL('/en?query=empty&topic=design&page=2')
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
    await page.goto('/en?query=slow')
    await expect(page.getByRole('searchbox')).toBeEnabled()
    await page.getByRole('link', { name: 'English event', exact: true }).click()
    await expect(page.getByRole('status')).toHaveText('Loading event…', { useInnerText: true })
    await expect(page.getByRole('status').locator(':scope > div').first()).toHaveCSS(
        'background-color',
        'rgb(32, 33, 29)',
    )
    await expect(page.getByRole('heading', { name: 'English event', exact: true })).toBeVisible()
})

test.describe('публичная страница мероприятия', () => {
    test('изолирует детали снятого события между сессиями на одном URL', async ({
        baseURL,
        browser,
        context,
        page,
    }) => {
        const url = new URL('/en/events/cabinet-unpublished', baseURL).href
        const title = 'Русское название без перевода'
        const body = 'Full details allowed by the event API'
        await context.addCookies([
            {
                name: 'eventhub-participant-session',
                value: 'cabinet-event-confirmed',
                url: new URL(url).origin,
            },
        ])
        const memberResponse = await page.goto(url)
        expect(memberResponse?.status()).toBe(200)
        await expect(page.getByRole('heading', { name: title, exact: true })).toBeVisible()
        await expect(page.getByText(body, { exact: true })).toBeVisible()
        await expect(page.locator('head meta[name="robots"]')).toHaveAttribute('content', 'noindex')
        const head = await page.locator('head').innerHTML()
        expect(head).not.toContain(title)
        expect(head).not.toContain(body)

        const guest = await browser.newPage()

        try {
            const response = await guest.goto(url)
            expect(response?.status()).toBe(200)
            await expect(guest.getByRole('heading', { level: 1 })).toHaveText(
                'This event is no longer published',
            )
            const html = await response?.text()
            expect(html).not.toContain(title)
            expect(html).not.toContain(body)
            await expect(guest.locator('head meta[name="robots"]')).toHaveAttribute(
                'content',
                'noindex',
            )
        } finally {
            await guest.close()
        }
    })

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
            await expect(page.getByRole('link', { name: 'Register', exact: true })).toHaveCount(0)
        })
    }

    test('неизвестный идентификатор показывает экран ошибки с HTTP 200 и запретом индексирования', async ({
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
    await page.goto('/en')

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

// Playwright registers parameterized tests with a loop; it has no test.each API.
// oxlint-disable-next-line vitest/prefer-each
for (const theme of ['light', 'dark']) {
    test(`программа мероприятия соответствует прототипу v3: ${theme}`, async ({
        page,
    }, testInfo) => {
        test.setTimeout(90_000)
        await page.goto('/en/events/catalog-programme')
        await page.evaluate(async () => {
            document.documentElement.dataset.theme = 'light'
            await document.fonts.ready
        })
        const row = page.locator('[aria-labelledby="event-programme"] li').first()
        await expect(row).toBeVisible()

        await page.evaluate((value) => {
            document.documentElement.dataset.theme = value
        }, theme)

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
                color: theme === 'light' ? 'rgb(184, 60, 24)' : 'rgb(255, 152, 119)',
                lineHeight: '22.4px',
            })
            expect(styles.title).toStrictEqual({
                family: 'Manrope, "Trebuchet MS", sans-serif',
                size: '16px',
                weight: '700',
                color: theme === 'light' ? 'rgb(32, 33, 29)' : 'rgb(242, 238, 228)',
                lineHeight: '25.6px',
            })
            expect(styles.description).toStrictEqual({
                family: 'Manrope, "Trebuchet MS", sans-serif',
                size: '14px',
                weight: '400',
                color: theme === 'light' ? 'rgb(85, 87, 79)' : 'rgb(194, 192, 182)',
                lineHeight: '22.4px',
            })
            expect(styles.firstColumn).toBe(width < 768 ? '64px' : '88px')
            expect(styles.gap).toBe(width < 768 ? '12px' : '20px')
            expect(styles.padding).toBe('18px')
            expect(styles.overflows).toBe(false)
            await page.locator('[aria-labelledby="event-programme"]').screenshot({
                path: testInfo.outputPath(`programme-${theme}-${width}.png`),
            })
        }

        const response = await page.request.get('/en/events/catalog-programme')
        const html = await response.text()
        expect(html).toContain('How product development is changing')
    })
}

const widths = [320, 390, 768, 1440, 1920]

// oxlint-disable-next-line vitest/prefer-each
for (const [locale, theme] of [
    ['ru', 'light'],
    ['ru', 'dark'],
    ['en', 'light'],
    ['en', 'dark'],
] as const) {
    test(`поиск и фильтры афиши: два ряда и мобильное раскрытие ${locale} ${theme}`, async ({
        page,
    }, testInfo) => {
        test.setTimeout(60_000)
        await page.goto(`/${locale}?city=moscow&topic=frontend&page_size=3`)
        const form = page.getByRole('search')
        const toggle = form.getByRole('button', {
            name: locale === 'ru' ? 'Фильтры' : 'Filters',
            exact: true,
        })
        const fields = page.locator('#catalog-filter-fields')

        await page.evaluate((value) => {
            document.documentElement.dataset.theme = value
        }, theme)

        for (const width of widths) {
            await page.setViewportSize({ width, height: 1000 })

            if (width < 768) {
                await expect(toggle).toBeVisible()
                await expect(fields).toBeHidden()
                await toggle.click()
                await expect(toggle).toHaveAttribute('aria-expanded', 'true')
            } else {
                await expect(toggle).toBeHidden()
            }

            await expect(fields).toBeVisible()
            const geometry = await form.evaluate((element) => {
                const row = element.querySelector('[data-catalog-search-row]')!
                const filters = element.querySelector('#catalog-filter-fields')!
                const sharing = document.querySelector('[data-catalog-results-toolbar]')!
                return {
                    shareBelowFilters:
                        !element.contains(sharing) &&
                        sharing.getBoundingClientRect().top >=
                            element.getBoundingClientRect().bottom,
                    separateRows:
                        filters.getBoundingClientRect().top >=
                        row.getBoundingClientRect().bottom + 14,
                    submitButton: row.querySelector('[type="submit"]') !== null,
                    columns: getComputedStyle(filters).gridTemplateColumns.split(' ').length,
                    border: getComputedStyle(filters).borderTopWidth,
                    overflow: document.documentElement.scrollWidth > window.innerWidth,
                }
            })
            const desktopColumns = width <= 1120 ? 2 : 4
            expect(geometry).toMatchObject({
                separateRows: true,
                shareBelowFilters: true,
                submitButton: false,
                columns: width < 768 ? 1 : desktopColumns,
                border: '1px',
                overflow: false,
            })
            await form.screenshot({
                path: testInfo.outputPath(`toolbar-${locale}-${theme}-${width}.png`),
            })

            if (width < 768) {
                await toggle.click()
                await expect(toggle).toHaveAttribute('aria-expanded', 'false')
                await expect(fields).toBeHidden()
            }
        }
    })
}

test('поиск и фильтры афиши: отправка и очистка полей', async ({ page }) => {
    page.setDefaultTimeout(10_000)
    await page.setViewportSize({ width: 390, height: 900 })
    await page.goto('/en?city=moscow&topic=frontend&page_size=3')
    const toggle = page.getByRole('button', { name: 'Filters', exact: true })
    await toggle.click()
    await page.getByRole('searchbox').fill('event')
    await expect(page).toHaveURL(/query=event/)
    await page.getByLabel('From date', { exact: true }).fill('2026-12-01')
    await page.getByLabel('To date', { exact: true }).fill('2026-12-31')
    await page.getByRole('checkbox').check()
    await expect(page).toHaveURL(
        (url) =>
            url.searchParams.get('query') === 'event' &&
            url.searchParams.get('available_only') === 'true',
    )
    const params = new URL(page.url()).searchParams

    for (const [key, value] of Object.entries({
        query: 'event',
        city: 'moscow',
        topic: 'frontend',
        page_size: '3',
        date_from: '2026-12-01',
        date_to: '2026-12-31',
        available_only: 'true',
    })) {
        expect(params.getAll(key)).toStrictEqual([value])
    }

    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await page.getByLabel('From date', { exact: true }).fill('')
    await page.getByLabel('To date', { exact: true }).fill('')
    await page.getByRole('checkbox').uncheck()
    await page.locator('#catalog-city').selectOption('')
    await page.locator('#catalog-topic').selectOption('')
    await expect(page).not.toHaveURL(/date_from|date_to|available_only|city=|topic=/)
})

test('фильтры применяются без перезагрузки, сохраняют URL, черновик поиска и историю', async ({
    page,
}) => {
    await page.goto('/en?page=3&page_size=5&tag=one&tag=two')
    await expect(page.locator('#catalog-city')).toBeEnabled()
    await page.evaluate(() => {
        document.documentElement.dataset.navigationProbe = 'same-document'
    })
    await page.getByRole('searchbox').fill('empty')
    await page.locator('#catalog-city').selectOption('moscow')
    await expect(page).toHaveURL(/city=moscow/)
    expect(new URL(page.url()).searchParams.get('query')).toBe('empty')
    expect(new URL(page.url()).searchParams.has('page')).toBe(false)
    expect(new URL(page.url()).searchParams.get('page_size')).toBe('5')
    expect(new URL(page.url()).searchParams.getAll('tag')).toEqual(['one', 'two'])
    await expect(page.getByRole('searchbox')).toHaveValue('empty')
    await page.locator('#catalog-topic').selectOption('frontend')
    await page.getByRole('checkbox').check()
    await expect(page).toHaveURL(/available_only=true/)
    expect(new URL(page.url()).searchParams.get('topic')).toBe('frontend')
    await page.getByRole('checkbox').uncheck()
    await expect(page).not.toHaveURL(/available_only/)
    await page.goBack()
    await expect(page.getByRole('checkbox')).toBeChecked()
    await page.goForward()
    await expect(page.getByRole('checkbox')).not.toBeChecked()
    await page.getByRole('searchbox').press('Enter')
    await expect(page).toHaveURL(/query=empty/)
    await expect(page.getByRole('status')).toHaveText('No events found')
    await expect(page.locator('html')).toHaveAttribute('data-navigation-probe', 'same-document')

    const sharedUrl = page.url()
    await page.goto(sharedUrl)
    await expect(page.locator('#catalog-city')).toHaveValue('moscow')
    await expect(page.locator('#catalog-topic')).toHaveValue('frontend')
    await expect(page.getByRole('searchbox')).toHaveValue('empty')
    await expect(page.getByRole('status')).toHaveText('No events found')
})

test('даты применяются после ввода, неверный диапазон не отправляется', async ({ page }) => {
    await page.goto('/en?date_from=2026-12-01&date_to=2026-12-31')
    const from = page.getByLabel('From date', { exact: true })
    const to = page.getByLabel('To date', { exact: true })
    await expect(from).toBeEnabled()
    await from.fill('2027-01-01')
    await from.blur()
    await expect(page.locator('#catalog-date-error')).toHaveText(
        'The end date must not be earlier than the start date.',
    )
    await expect(page).toHaveURL(/date_from=2026-12-01/)
    await expect(page.getByRole('button', { name: 'Share selection', exact: true })).toBeDisabled()
    await to.fill('2027-01-31')
    await expect(page).toHaveURL(/date_from=2027-01-01&date_to=2027-01-31/)
    await expect(page.locator('#catalog-date-error')).toHaveCount(0)
    await from.fill('')
    await to.fill('')
    await to.blur()
    await expect(page).not.toHaveURL(/date_from|date_to/)
})

test('редактирование фильтров во время загрузки не теряет следующий выбор даты', async ({
    page,
}) => {
    await page.goto('/en?tag=slow-filter')
    const city = page.locator('#catalog-city')
    const from = page.getByLabel('From date', { exact: true })
    await expect(city).toBeEnabled()
    await city.selectOption('moscow')
    await expect(page.getByRole('search')).toHaveAttribute('aria-busy', 'true')
    await expect(from).toBeEnabled()
    await from.fill('2026-12-15')
    await expect(page).toHaveURL(/city=moscow/)
    await expect(page).toHaveURL(/date_from=2026-12-15/)
    await expect(from).toHaveValue('2026-12-15')
    await expect(city).toHaveValue('moscow')
})

test('быстрая отмена выбора не оставляет устаревший фильтр в URL', async ({ page }) => {
    await page.goto('/en?tag=slow-filter')
    const city = page.locator('#catalog-city')
    await expect(city).toBeEnabled()
    await city.selectOption('moscow')
    await expect(page.getByRole('search')).toHaveAttribute('aria-busy', 'true')
    await city.selectOption('')
    await expect(page.getByRole('search')).toHaveAttribute('aria-busy', 'false')
    await expect(page).not.toHaveURL(/city=/)
    await expect(city).toHaveValue('')
    await expect(page.getByRole('button', { name: 'Share selection', exact: true })).toBeEnabled()
})

test.describe('копирование подборки', () => {
    // Real clipboard contents are shared between browser contexts.
    test.describe.configure({ mode: 'serial' })

    test('копирует точный URL в настоящий буфер, показывает сообщение сверху и скрывает через 2 секунды', async ({
        context,
        page,
    }) => {
        await context.grantPermissions(['clipboard-read', 'clipboard-write'])
        const url =
            '/ru?query=event&city=moscow&topic=frontend&date_from=2026-12-01&date_to=2026-12-31&available_only=true&page_size=5'
        await page.goto(url)
        const button = page.getByRole('button', { name: 'Поделиться подборкой', exact: true })
        await expect(button).toBeEnabled()
        await page.clock.install()
        await button.click()
        const tooltip = page.getByRole('tooltip')
        await expect(tooltip).toHaveText('Ссылка на подборку скопирована')
        expect(await page.evaluate(async () => navigator.clipboard.readText())).toBe(page.url())
        const anchor = await button.boundingBox()
        const message = await tooltip.boundingBox()
        expect(message!.y + message!.height).toBeLessThanOrEqual(anchor!.y)
        await page.clock.fastForward(1500)
        await expect(tooltip).toBeVisible()
        await page.clock.fastForward(600)
        await expect(tooltip).toBeHidden()
        // Hover and focus must not reopen an expired confirmation.
        await button.hover()
        await expect(tooltip).toBeHidden()
    })

    test('копирует ссылку, даже если браузер поддерживает системное меню поделиться', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            Object.defineProperty(navigator, 'share', {
                configurable: true,
                value: async () => {
                    document.documentElement.dataset.nativeShareCalled = 'true'
                },
            })
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: {
                    writeText: async (text: string) => {
                        document.documentElement.dataset.copiedSelection = text
                    },
                },
            })
        })
        await page.goto('/en?city=moscow')
        const button = page.getByRole('button', { name: 'Share selection', exact: true })
        await button.click()
        await expect(page.locator('html')).toHaveAttribute('data-copied-selection', page.url())
        await expect(page.locator('html')).not.toHaveAttribute('data-native-share-called')
        await expect(page.getByRole('tooltip')).toHaveText('Selection link copied')
    })

    for (const mode of ['missing', 'denied'] as const) {
        test(`резервное копирование пишет настоящий буфер при недоступном Clipboard API: ${mode}`, async ({
            context,
            page,
        }) => {
            await context.grantPermissions(['clipboard-read', 'clipboard-write'])
            await page.addInitScript((state) => {
                Object.defineProperty(navigator, 'clipboard', {
                    configurable: true,
                    value:
                        state === 'missing'
                            ? undefined
                            : {
                                  writeText: async () => {
                                      throw new DOMException('Denied', 'NotAllowedError')
                                  },
                              },
                })
            }, mode)
            await page.setViewportSize({ width: 320, height: 900 })
            await page.goto('/en?city=moscow&topic=frontend&page_size=5')
            const button = page.getByRole('button', { name: 'Share selection', exact: true })
            await button.click()
            const tooltip = page.getByRole('tooltip')
            await expect(tooltip).toHaveText('Selection link copied')
            const copied = await page.evaluate(async () => {
                Reflect.deleteProperty(navigator, 'clipboard')
                return navigator.clipboard.readText()
            })
            expect(copied).toBe(page.url())
            await expect(button).toBeFocused()
            await expect(page.locator('textarea')).toHaveCount(0)
            const anchor = await button.boundingBox()
            const message = await tooltip.boundingBox()
            expect(message!.y + message!.height).toBeLessThanOrEqual(anchor!.y)
            expect(message!.x).toBeGreaterThanOrEqual(0)
            expect(message!.x + message!.width).toBeLessThanOrEqual(320)
        })
    }

    test('повторное копирование перезапускает двухсекундный таймер', async ({ context, page }) => {
        await context.grantPermissions(['clipboard-read', 'clipboard-write'])
        await page.goto('/en')
        const button = page.getByRole('button', { name: 'Share selection', exact: true })
        await expect(button).toBeEnabled()
        await page.clock.install()
        await button.click()
        const tooltip = page.getByRole('tooltip')
        await expect(tooltip).toBeVisible()
        await page.clock.fastForward(1500)
        await button.click()
        await expect(tooltip).toBeVisible()
        await page.clock.fastForward(1500)
        await expect(tooltip).toBeVisible()
        await page.clock.fastForward(600)
        await expect(tooltip).toBeHidden()
    })

    test('ошибка обоих способов копирования показывается сверху и исчезает через 2 секунды', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            Object.defineProperty(navigator, 'clipboard', {
                configurable: true,
                value: {
                    writeText: async () => {
                        throw new DOMException('Denied', 'NotAllowedError')
                    },
                },
            })
            Object.defineProperty(document, 'execCommand', {
                configurable: true,
                value: () => false,
            })
        })
        await page.goto('/en')
        const button = page.getByRole('button', { name: 'Share selection', exact: true })
        await expect(button).toBeEnabled()
        await page.clock.install()
        await button.click()
        const tooltip = page.getByRole('tooltip')
        await expect(tooltip).toHaveText('Could not copy the link. Copy it from the address bar.')
        const anchor = await button.boundingBox()
        const message = await tooltip.boundingBox()
        expect(message!.y + message!.height).toBeLessThanOrEqual(anchor!.y)
        await expect(button).toBeEnabled()
        await expect(page.locator('textarea')).toHaveCount(0)
        await page.clock.fastForward(2100)
        await expect(tooltip).toBeHidden()
    })
})

test('превью подборки содержит абсолютные OG-ссылки и PNG без авторизации', async ({ page }) => {
    const path = '/en?city=moscow&topic=frontend&page_size=5'
    await page.goto(path)
    await expect(page.locator('meta[property="og:title"]')).toHaveAttribute(
        'content',
        'Events · EventHub',
    )
    await expect(page.locator('meta[property="og:description"]')).toHaveAttribute(
        'content',
        'Browse events on EventHub.',
    )
    const canonical = await page.locator('link[rel="canonical"]').getAttribute('href')
    const ogUrl = await page.locator('meta[property="og:url"]').getAttribute('content')
    expect(ogUrl).toBe(canonical)
    expect(new URL(ogUrl!).pathname).toBe('/en')
    expect(new URL(ogUrl!).searchParams.get('city')).toBe('moscow')
    expect(new URL(ogUrl!).searchParams.get('topic')).toBe('frontend')
    const image = await page.locator('meta[property="og:image"]').getAttribute('content')
    expect(image).toMatch(/^https?:\/\//)
    const response = await page.request.get(new URL(image!).pathname)
    expect(response.ok()).toBe(true)
    expect(response.headers()['content-type']).toContain('image/png')
    const bytes = await response.body()
    expect([...bytes.subarray(0, 8)]).toStrictEqual([137, 80, 78, 71, 13, 10, 26, 10])
})

test('классификация мероприятий: подписи API, коды фильтров и сохранение URL', async ({ page }) => {
    await page.goto('/en?city=moscow&topic=frontend&page_size=3')
    await expect(page.locator('#catalog-city')).toHaveValue('moscow')
    await expect(page.locator('#catalog-topic')).toHaveValue('frontend')
    await expect(page.locator('[data-event-id] [data-event-classification]')).toHaveText(
        'Moscow · Frontend',
    )

    for (const theme of ['light', 'dark']) {
        await page.evaluate((value) => {
            document.documentElement.dataset.theme = value
        }, theme)
        const metadata = await page
            .locator('[data-event-id] [data-event-classification]')
            .evaluate((element) => {
                const style = getComputedStyle(element)
                return {
                    size: style.fontSize,
                    color: style.color,
                    gap: style.columnGap,
                    display: style.display,
                }
            })
        expect(metadata).toStrictEqual({
            size: '14px',
            color: theme === 'light' ? 'rgb(85, 87, 79)' : 'rgb(194, 192, 182)',
            gap: '8px',
            display: 'flex',
        })
    }

    await page.getByRole('button', { name: 'RU, Русский' }).click()
    await expect(page.locator('#catalog-city:visible')).toHaveValue('moscow')
    await expect(page.locator('#catalog-city:visible option:checked')).toHaveText('Москва')
    await expect(page).toHaveURL(/city=moscow&topic=frontend&page_size=3/)
    await page.goto('/en?city=unknown-code&query=empty')
    await expect(page.locator('#catalog-city')).toHaveValue('unknown-code')
    await expect(page.locator('#catalog-city option:checked')).toHaveText('unknown-code')
    await page.locator('#catalog-city').selectOption('moscow')
    await expect(page).toHaveURL(/city=moscow/)
    expect(new URL(page.url()).searchParams.get('city')).toBe('moscow')
    expect(new URL(page.url()).searchParams.get('query')).toBe('empty')
    await page.goto('/en/events/catalog-one')
    await expect(page.locator('header [data-event-classification]')).toHaveText('FrontendMoscow')

    for (const theme of ['light', 'dark']) {
        await page.evaluate((value) => {
            document.documentElement.dataset.theme = value
        }, theme)

        for (const width of widths) {
            await page.setViewportSize({ width, height: 900 })
            const badge = await page
                .locator('header [data-event-classification] > span')
                .first()
                .evaluate((element) => {
                    const style = getComputedStyle(element)
                    const context = new OffscreenCanvas(1, 1).getContext('2d')

                    if (!context) {
                        throw new Error('Canvas 2D context unavailable')
                    }

                    context.fillStyle = style.backgroundColor
                    context.fillRect(0, 0, 1, 1)

                    return {
                        size: style.fontSize,
                        weight: style.fontWeight,
                        lineHeight: style.lineHeight,
                        minHeight: style.minHeight,
                        padding: style.padding,
                        background: [...context.getImageData(0, 0, 1, 1).data],
                        color: style.color,
                    }
                })
            expect(badge).toStrictEqual({
                size: '14px',
                weight: '700',
                lineHeight: '20px',
                minHeight: '26px',
                padding: '4px 10px',
                background: [32, 33, 29, 255],
                color: 'rgb(255, 253, 248)',
            })
            expect(
                await page.evaluate(
                    () => document.documentElement.scrollWidth <= window.innerWidth,
                ),
            ).toBe(true)
        }
    }
})

// oxlint-disable-next-line vitest/prefer-each
for (const [id, locale] of ['catalog-one', 'catalog-long', 'catalog-empty-texts'].flatMap((id) =>
    ['ru', 'en'].map((language) => [id, language] as const),
)) {
    const hasLead = id !== 'catalog-empty-texts' && (id !== 'catalog-one' || locale !== 'en')
    test(`тексты мероприятия: порядок, стили, метаданные ${id} ${locale}`, async ({
        page,
    }, testInfo) => {
        test.setTimeout(120_000)

        await page.goto(`/${locale}/events/${id}`)
        await expect(page.locator('#event-about')).toHaveCount(id === 'catalog-empty-texts' ? 0 : 1)

        for (const theme of ['light', 'dark']) {
            await page.evaluate((value) => {
                document.documentElement.dataset.theme = value
            }, theme)

            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 })
                const geometry = await page.locator('article > header').evaluate((hero) => {
                    const title = hero.querySelector('h1')!
                    const lead = hero.querySelector('[data-event-lead]')
                    const meta = hero.querySelector('[data-event-metadata]')!
                    const padding = Number.parseFloat(getComputedStyle(hero).paddingBottom)
                    return {
                        bottom:
                            hero.getBoundingClientRect().bottom -
                            padding -
                            meta.getBoundingClientRect().bottom,
                        overlap:
                            (lead ?? title).getBoundingClientRect().bottom >
                            meta.getBoundingClientRect().top,
                        lead: lead
                            ? {
                                  font: getComputedStyle(lead).fontFamily,
                                  size: getComputedStyle(lead).fontSize,
                                  weight: getComputedStyle(lead).fontWeight,
                                  color: getComputedStyle(lead).color,
                                  maxWidth: getComputedStyle(lead).maxWidth,
                                  marginBottom: getComputedStyle(lead).marginBottom,
                              }
                            : null,
                        overflow: document.documentElement.scrollWidth > window.innerWidth,
                    }
                })
                expect(Math.abs(geometry.bottom)).toBeLessThanOrEqual(1)
                expect(geometry.overlap).toBe(false)
                expect(geometry.overflow).toBe(false)

                if (!hasLead) {
                    expect(geometry.lead).toBeNull()
                } else {
                    expect(geometry.lead).toMatchObject({
                        size: width < 768 ? '16px' : '18px',
                        weight: '400',
                        color: 'rgb(32, 33, 29)',
                        maxWidth: '700px',
                        marginBottom: '28px',
                    })
                    expect(geometry.lead?.font).toContain('Manrope')
                }

                await page.locator('article > header').screenshot({
                    path: testInfo.outputPath(`hero-${id}-${locale}-${theme}-${width}.png`),
                })
            }
        }
    })
}

test('время мероприятия: диапазон, длительность и неизвестное окончание', async ({ page }) => {
    await page.goto('/ru/events/catalog-one')
    await expect(page.locator('[data-event-interval]')).toHaveText('02:30–05:30')
    await expect(page.locator('[data-event-interval]').locator('..')).not.toContainText('3 ч')
    await page.goto('/en/events/catalog-one')
    await expect(page.locator('[data-event-interval]').locator('..')).not.toContainText('3 h')

    for (const width of widths) {
        await page.setViewportSize({ width, height: 900 })
        expect(
            await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
        ).toBe(true)
    }

    await page.goto('/en/events/catalog-empty-texts')
    await expect(page.locator('[data-event-interval]')).toHaveText('02:30')
    await expect(page.locator('[data-event-duration]')).toHaveCount(0)
})

test('обложка мероприятия: цвет каталога и орнамент баннера при переходе, смене локали и темы', async ({
    page,
}) => {
    test.setTimeout(90_000)
    await page.goto('/en')
    const artwork = await page
        .locator('[data-event-id="catalog-one"] [data-event-artwork]')
        .evaluate((element) => element.outerHTML)

    for (const query of ['?query=reordered', '?city=moscow']) {
        await page.goto(`/en${query}`)
        expect(
            await page
                .locator('[data-event-id="catalog-one"] [data-event-artwork]')
                .evaluate((element) => element.outerHTML),
        ).toBe(artwork)
    }

    const art = page.locator('[data-event-id="catalog-one"] [data-event-artwork]')
    const color = await art.locator('rect').getAttribute('fill')

    await page.getByRole('link', { name: 'English event', exact: true }).click()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('English event')
    await expect(page.locator('article:visible > header [data-event-artwork]')).toHaveCount(1)
    for (const locale of ['ru', 'en']) {
        await page.goto(`/${locale}/events/catalog-one`)

        for (const theme of ['light', 'dark']) {
            await page.evaluate((value) => {
                document.documentElement.dataset.theme = value
            }, theme)

            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 })
                const hero = page.locator('article:visible > header')
                const fill = color
                const screenshot = await hero.screenshot()
                const palette = await page.evaluate(
                    async ({ bytes, color }) => {
                        const image = await createImageBitmap(
                            new Blob([new Uint8Array(bytes)], { type: 'image/png' }),
                        )
                        const canvas = new OffscreenCanvas(image.width, image.height)
                        const context = canvas.getContext('2d')!
                        context.drawImage(image, 0, 0)
                        const pixels = context.getImageData(0, 0, image.width, image.height).data
                        const rgb = [1, 3, 5].map((start) =>
                            Number.parseInt(color!.slice(start, start + 2), 16),
                        )
                        let background = 0
                        let ink = 0

                        for (let i = 0; i < pixels.length; i += 4) {
                            if (
                                pixels[i] === rgb[0] &&
                                pixels[i + 1] === rgb[1] &&
                                pixels[i + 2] === rgb[2]
                            ) {
                                background++
                            }

                            if (pixels[i] === 32 && pixels[i + 1] === 33 && pixels[i + 2] === 29) {
                                ink++
                            }
                        }

                        return {
                            background: background / (pixels.length / 4),
                            ink: ink / (pixels.length / 4),
                        }
                    },
                    { bytes: [...screenshot], color: fill },
                )
                // Compare rendered pixels, not just SVG source: a dark scrim must fail this check.
                expect(palette.background).toBeGreaterThan(0.5)
                expect(palette.ink).toBeGreaterThan(0.005)
                const ornament = hero.locator('[data-event-artwork]')
                await expect(ornament).toHaveCSS('position', 'absolute')
                await expect(ornament).toHaveCSS('border-top-color', 'rgb(32, 33, 29)')
                if (width >= 768) {
                    const ring = await ornament.boundingBox()
                    const date = await ornament.locator('..').locator(':scope > [aria-hidden=true]').last().boundingBox()
                    expect(Math.abs(ring!.x + ring!.width / 2 - date!.x - date!.width / 2)).toBeLessThan(1)
                    expect(Math.abs(ring!.y + ring!.height / 2 - date!.y - date!.height / 2)).toBeLessThan(1)
                }
                expect(
                    await page.evaluate(
                        () => document.documentElement.scrollWidth <= window.innerWidth,
                    ),
                ).toBe(true)
            }
        }
    }
})

test('шкала мест: вычисленные цвета и сохранность действий в обеих темах', async ({ page }) => {
    test.setTimeout(90_000)

    for (const [id, light, dark] of [
        ['catalog-one', 'rgb(36, 107, 69)', 'rgb(133, 215, 164)'],
        ['catalog-low-seats', 'rgb(135, 91, 8)', 'rgb(242, 198, 109)'],
        ['catalog-closed', 'rgb(178, 56, 44)', 'rgb(255, 157, 142)'],
    ] as const) {
        await page.setViewportSize({ width: 1440, height: 900 })
        await page.goto(`/en/events/${id}`)

        for (const theme of ['light', 'dark']) {
            await page.evaluate((value) => {
                document.documentElement.dataset.theme = value
            }, theme)
            const colors = await page
                .locator('aside [aria-hidden="true"]:has(> span[style])')
                .evaluate((meter) => ({
                    background: getComputedStyle(meter).backgroundColor,
                    fill: getComputedStyle(meter.querySelector('span')!).backgroundColor,
                }))
            expect(colors.background).toBe(
                theme === 'light' ? 'rgb(234, 231, 223)' : 'rgb(43, 45, 38)',
            )
            expect(colors.fill).toBe(theme === 'light' ? light : dark)
        }
    }
})

test('локализация связанных объектов: готовые тексты и длинный контент без переполнения', async ({
    page,
}) => {
    test.setTimeout(90_000)

    for (const locale of ['ru', 'en']) {
        const response = await page.goto(`/${locale}/events/catalog-one`)
        const html = await response!.text()
        expect(html).toContain('Биография без перевода')
        expect(html).toContain('Conference hall')
        expect(html).not.toContain('bioRu')
        await page.goto(`/${locale}/events/catalog-long`)

        for (const theme of ['light', 'dark']) {
            await page.evaluate((value) => {
                document.documentElement.dataset.theme = value
            }, theme)

            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 })
                expect(
                    await page.evaluate(
                        () => document.documentElement.scrollWidth <= window.innerWidth,
                    ),
                ).toBe(true)
            }
        }
    }
})

test('из каталога гость проходит вход и сохраняет событие, язык и групповой режим', async ({
    page,
}) => {
    test.setTimeout(60_000)
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/en')
    await page.locator('[data-event-id="catalog-one"] a').first().click()
    const labels = getMessages('en')
    await expect(
        page.getByRole('link', { name: labels.booking.register, exact: true }),
    ).toBeVisible({ timeout: 15_000 })
    await page.getByRole('link', { name: labels.booking.registerColleagues }).click()
    await expect(page).toHaveURL(/\/en\/events\/catalog-one\/registration\?mode=group$/)
    await page.getByRole('textbox', { name: labels.auth.email }).fill('cabinet-b@example.test')
    await page.getByRole('button', { name: labels.auth.sendCode }).click()
    await page.getByRole('textbox', { name: labels.auth.code }).fill('123456')
    await page.getByRole('button', { name: labels.auth.verifyCode }).click()
    await expect(
        page.getByRole('radio', { name: labels.registration.group, exact: true }),
    ).toBeChecked({ timeout: 15_000 })
    await expect(page).toHaveURL(/\/en\/events\/catalog-one\/registration\?mode=group$/)
})

test('интервал пагинации афиши одинаков для карточек и пустой дальней страницы', async ({
    page,
}) => {
    for (const path of [
        '/en?query=workshop&topic=frontend&date_from=2026-12-11&page_size=1',
        '/en?query=workshop&topic=frontend&date_from=2026-12-11&page_size=1&page=100',
    ]) {
        await page.goto(path)
        const pagination = page.locator('[data-slot="pagination"]')
        await expect(pagination).toBeVisible()

        for (const width of [390, 767, 768, 1280]) {
            await page.setViewportSize({ width, height: 900 })
            await expect
                .poll(async () =>
                    pagination.evaluate(
                        (element) =>
                            element.getBoundingClientRect().top -
                            element.previousElementSibling!.getBoundingClientRect().bottom,
                    ),
                )
                .toBe(width < 768 ? 16 : 32)
        }
    }

    await page.goto('/en')
    await expect(page.locator('[data-slot="pagination"]')).toHaveCount(0)
})

test('страницы подборки сохраняют фильтры, новое условие сбрасывает номер', async ({ page }) => {
    await page.goto('/en?query=workshop&topic=frontend&date_from=2026-12-11&page_size=1&page=100')
    await page.getByRole('link', { name: 'Previous page' }).click()
    await expect(page).toHaveURL(/page=2/)
    await page.getByRole('link', { name: 'Previous page' }).click()
    await expect(page.locator('[data-event-id]')).toHaveAttribute(
        'data-event-id',
        'catalog-low-seats',
    )
    await page.getByRole('link', { name: 'Next page' }).click()
    await expect(page).toHaveURL(/page=2/)
    await expect(page.locator('[data-event-id]')).toHaveAttribute('data-event-id', 'catalog-closed')
    await page.reload()
    await expect(page.locator('[data-event-id]')).toHaveAttribute('data-event-id', 'catalog-closed')
    const available = page.getByRole('checkbox')
    await expect(available).toBeEnabled()
    await available.press('Space')
    await expect(page.locator('[data-event-id]')).toHaveAttribute(
        'data-event-id',
        'catalog-low-seats',
    )
    expect(new URL(page.url()).searchParams.has('page')).toBe(false)
})

test.describe('серверная подборка', () => {
    test.use({ javaScriptEnabled: false })
    test('показывает нормализованные результаты, превью и актуальный остаток без JavaScript', async ({
        page,
        request,
    }) => {
        const path =
            '/en?query=workshop&city=moscow&topic=frontend&available_only=true&date_to=2026-12-10&date_from=2026-02-31&page=1&page_size=20&utm_source=test'
        const fixture = 'http://127.0.0.1:4101/fixtures/catalog/seats?remaining='

        try {
            await request.put(`${fixture}1`)
            await page.goto(path)
            const item = page.locator('[data-event-id]')
            await expect(item).toHaveAttribute('data-event-id', 'catalog-one')
            await expect(item.locator('a').first()).toBeVisible()
            await expect(item.locator('a').first()).toHaveAttribute(
                'href',
                '/en/events/catalog-one',
            )
            await expect(page.locator('#catalog-city')).toHaveValue('moscow')
            await expect(page.locator('input[type=date]').first()).toHaveValue('')
            await expect(page.locator('head meta[property="og:title"]')).toHaveAttribute(
                'content',
                'Events · EventHub',
            )
            await expect(page.locator('head meta[property="og:description"]')).toHaveAttribute(
                'content',
                'Browse events on EventHub.',
            )
            const canonical = new URL(
                (await page.locator('link[rel=canonical]').getAttribute('href'))!,
            )
            expect(Object.fromEntries(canonical.searchParams)).toEqual({
                query: 'workshop',
                city: 'moscow',
                topic: 'frontend',
                date_to: '2026-12-10',
                available_only: 'true',
            })
            await expect(page.locator('meta[property="og:url"]')).toHaveAttribute(
                'content',
                canonical.href,
            )
            const image = await request.get(
                (await page.locator('meta[property="og:image"]').getAttribute('content'))!,
            )
            expect(image.headers()['content-type']).toContain('image/png')
            await request.put(`${fixture}0`)
            await page.reload()
            await expect(item).toHaveCount(0)
            await expect(page.getByText('No events found', { exact: true })).toBeVisible()
            await expect(page.getByRole('link', { name: 'Clear filters' })).toHaveAttribute(
                'href',
                '/en',
            )
        } finally {
            await request.put(`${fixture}1`)
        }
    })
    test('публикует метаданные мероприятия и ссылки sitemap без JavaScript', async ({
        baseURL,
        page,
        request,
    }) => {
        await page.goto('/en/events/catalog-one')
        await expect(
            page.getByRole('heading', { name: 'English event', exact: true }),
        ).toBeVisible()
        await expect(page).toHaveTitle('English event')
        await expect(page.locator('meta[name=description]')).toHaveAttribute(
            'content',
            'English event body',
        )
        await expect(page.locator('link[rel=canonical]')).toHaveAttribute(
            'href',
            new URL('/en/events/catalog-one', baseURL).href,
        )

        for (const locale of ['ru', 'en']) {
            await expect(page.locator(`link[hreflang="${locale}"]`)).toHaveAttribute(
                'href',
                new URL(`/${locale}/events/catalog-one`, baseURL).href,
            )
        }

        const sitemap = await request.get('/sitemap.xml')
        expect(sitemap.ok()).toBe(true)
        const xml = await sitemap.text()
        expect(xml).toContain('/en/events/catalog-one</loc>')
        expect(xml).not.toContain('unpublished')
        const group = page.getByRole('link', { name: 'Register colleagues', exact: true })
        await expect(group).toBeVisible()
        await group.press('Enter')
        await expect(page).toHaveURL(/\/en\/events\/catalog-one\/registration\?mode=group$/)
        await expect(
            page.getByRole('heading', { name: getMessages('en').registration.title }),
        ).toBeVisible()
        await expect(
            page.getByText(getMessages('en').registration.javascriptRequired),
        ).toBeVisible()
        await expect(
            page.getByRole('main').getByRole('status', {
                name: getMessages('en').auth.checkingSession,
                includeHidden: true,
            }),
        ).not.toBeVisible()
    })
})

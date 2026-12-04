import { expect, test } from '@playwright/test'

const baseURL = process.env.CABINET_PROTOTYPE_BASE_URL ?? 'http://localhost:3101'

test.use({ baseURL })

test.beforeEach(async ({ context }) => {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: 'cabinet-prototype',
            url: baseURL,
            httpOnly: true,
            sameSite: 'Lax',
        },
    ])
})

test('C01: личность, счётчики, URL, клавиатура и существующий диалог отмены', async ({ page }) => {
    await page.goto('/ru/cabinet')
    const main = page.getByRole('main')
    await expect(main.locator('header')).toContainText('Алексей Смирнов · cabinet@example.test')
    const current = main.getByRole('tab', { name: 'Предстоящие · 3' })
    const past = main.getByRole('tab', { name: 'Прошедшие · 1' })
    await expect(main.getByRole('tab')).toHaveCount(2)
    await expect(main.getByRole('tab', { name: /Отменённые/ })).toHaveCount(0)
    await expect(current).toHaveAttribute('aria-selected', 'true')
    await page.evaluate(async () => document.fonts.ready)
    const tabs = main.getByRole('tablist')
    expect(await tabs.evaluate((element) => element.getBoundingClientRect().height)).toBe(50)
    expect(await current.evaluate((element) => element.getBoundingClientRect().height)).toBe(40)
    expect(await past.evaluate((element) => element.getBoundingClientRect().height)).toBe(40)
    await expect(main.getByRole('tabpanel')).toHaveAttribute(
        'aria-labelledby',
        (await current.getAttribute('id')) ?? '',
    )
    await current.focus()
    await page.keyboard.press('ArrowRight')
    await expect(past).toBeFocused()
    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(/period=past$/)
    await expect(main.getByRole('heading', { name: 'Прошедшая конференция' })).toBeVisible()
    await current.click()
    await expect(page).toHaveURL(/period=current$/)
    await page.goBack()
    await expect(past).toHaveAttribute('aria-selected', 'true')
    await page.goForward()
    await expect(page).toHaveURL(/period=current$/)
    await expect(current).toHaveAttribute('aria-selected', 'true')
    await expect(main.getByText('Стоимость: 4 900 ₽', { exact: false }).first()).toBeVisible()
    const confirmedCard = main.getByRole('listitem').filter({
        has: page.getByRole('heading', { name: 'EventHub Conf 2099', exact: true }),
    })
    await confirmedCard
        .getByRole('button', {
            name: 'Отменить регистрацию: Алексей Смирнов',
            exact: true,
        })
        .click()
    const dialog = page.getByRole('dialog', { name: 'Отменить запись?' })
    await expect(dialog).toBeVisible()
    await expect(dialog).toContainText('Алексей Смирнов')
    await expect(dialog.getByRole('button', { name: 'Отменить запись', exact: true })).toBeEnabled()
    await dialog.getByRole('button', { name: 'Закрыть', exact: true }).last().click()
    await expect(dialog).toHaveCount(0)
    await expect(main.getByText('Найти событие')).toHaveCount(0)
    await expect(main.getByText('В календарь')).toHaveCount(0)
    await expect(main.getByRole('region', { name: 'Мероприятие перенесено' })).toHaveCount(0)
})

test('оплата использует сумму оставшихся мест своей группы, участник не получает действие автора', async ({
    context,
    page,
}) => {
    await page.goto('/ru/cabinet')
    const pendingCard = page.getByRole('listitem').filter({
        has: page.getByRole('heading', { name: 'Symfony, PostgreSQL и гонка за место' }),
    })
    const cancelledColleague = pendingCard.getByRole('listitem').filter({
        hasText: 'cancelled-colleague@example.test',
    })
    await expect(cancelledColleague).toContainText('Отменённый коллега')
    await expect(cancelledColleague).toContainText('Запись отменена')
    await expect(cancelledColleague.getByRole('button', { name: /^Отменить/ })).toHaveCount(0)
    const pay = page.getByRole('link', { name: 'Оплатить всю заявку · 9 800 ₽' })
    await expect(pay).toHaveAttribute(
        'href',
        '/ru/event-registrations/019b1000-0000-7000-8000-000000000006/checkout',
    )
    await expect(page.getByText(/Оплатите до.*2099.*18:47.*UTC\+3/)).toBeVisible()
    await pay.click()
    await expect(page).toHaveURL(
        '/ru/event-registrations/019b1000-0000-7000-8000-000000000006/checkout',
    )
    await page.goto('/ru/cabinet')
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: 'cabinet-prototype-member',
            url: baseURL,
        },
    ])
    await page.reload()
    await expect(page.getByRole('link', { name: /^Оплатить/ })).toHaveCount(0)
    await expect(
        page.getByText(/Общую оплату заявки может продолжить только её автор/),
    ).toBeVisible()
})

test('C05: реальный перенос и мобильные вкладки без переполнения', async ({ context, page }) => {
    await context.addCookies([
        {
            name: 'eventhub-participant-session',
            value: 'cabinet-prototype-rescheduled',
            url: baseURL,
        },
    ])
    await page.setViewportSize({ width: 390, height: 844 })
    await page.goto('/ru/cabinet')
    const notice = page.getByRole('region', { name: 'Мероприятие перенесено' })
    await expect(notice).toBeVisible()
    await expect(notice).toContainText('EventHub Conf 2099')
    await expect(notice.locator('time')).toHaveCount(1)
    await expect(page.getByRole('tab')).toHaveCount(2)
    await expect(page.getByRole('tab', { name: 'Прошедшие · 1' })).toHaveAttribute(
        'aria-selected',
        'false',
    )
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(390)
    await page.screenshot({ path: '/tmp/cabinet-c05-mobile.png', fullPage: true })
})

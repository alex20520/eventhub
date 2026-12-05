import type { Locale } from '#/i18n/messages'

import { afterEach, expect, it, vi } from 'vitest'
import { render } from 'vitest-browser-react'
import { page } from 'vitest/browser'

import { getMessages } from '#/i18n/messages'
import { eventFixture } from '#/tests/fixtures/catalog/event'
import {
    BookingPanel,
    MobileBookingBar,
} from '@/[locale]/(public)/events/[id]/_components/booking-panel'
import { EventDetails } from '@/[locale]/(public)/events/[id]/_components/event-details'

vi.mock('@/[locale]/(public)/events/[id]/_components/use-own-event-booking', () => ({
    useOwnEventBooking: () => ({ availability: null, ownBooking: { status: 'none' } }),
}))

afterEach(() => {
    delete document.documentElement.dataset.theme
})

function expectText(element: Element, size: number, lineHeight: number, weight = 400) {
    const style = getComputedStyle(element)
    expect(style.fontFamily).toContain('Manrope')
    expect(style.fontSize).toBe(`${size}px`)
    expect(style.lineHeight).toBe(`${lineHeight}px`)
    expect(style.fontWeight).toBe(String(weight))
}

const plainText = '<b>Описание / Description</b>\nВторая строка / Second line'
const longValue = 'ДлинноеЗначениеLongValue'.repeat(12)

const eventScreens = [320, 390, 768, 1440, 1920].flatMap((width) =>
    (['ru', 'en'] as const).flatMap((locale) =>
        ['light', 'dark'].map((theme) => ({ width, locale, theme })),
    ),
)

it.each(eventScreens)(
    'сохраняет роли события, plain text и переносы на $width px, $locale, $theme',
    async ({ locale, theme, width }) => {
        await page.viewport(width, 1200)

        document.documentElement.dataset.theme = theme
        const event = eventFixture({
            title: longValue,
            description: plainText,
            body: `${plainText}\n${longValue}`,
            speakers: [{ sourceId: 'speaker', position: 0, name: longValue, bio: plainText }],
            venue: { name: longValue, address: plainText },
            programmeItems: [
                {
                    id: 'talk',
                    title: plainText,
                    description: `${plainText}\n${longValue}`,
                    startsAt: '2026-12-11T03:30:00Z',
                },
            ],
        })
        const view = await render(<EventDetails {...event} locale={locale} />)
        const root = view.container
        const about = root.querySelector('#event-about')!
        const body = about.nextElementSibling!
        expectText(body, 16, 26)
        expect(body.textContent).toBe(event.body)
        expect(body.children).toHaveLength(0)
        expect(getComputedStyle(body).whiteSpace).toBe('pre-wrap')

        for (const heading of root.querySelectorAll('h2')) {
            const style = getComputedStyle(heading)
            expect(style.fontFamily).toContain('Prata')
            expect(style.fontSize).toBe(width < 768 ? '20px' : '22px')
            expect(style.fontWeight).toBe('400')
        }

        for (const heading of root.querySelectorAll('h3')) {
            expectText(heading, 14, 20, 700)
        }

        const programme = root.querySelector('[aria-labelledby="event-programme"]')!
        expectText(programme.querySelector('strong')!, 14, 20, 700)
        expectText(programme.querySelector('p')!, 14, 20)
        expect(programme.querySelector('strong')!.textContent).toBe(plainText)
        const timeStyle = getComputedStyle(programme.querySelector('time')!)
        expect(timeStyle.fontFamily).toContain('IBM Plex Mono')
        expect(timeStyle.fontSize).toBe('14px')
        expect(timeStyle.lineHeight).toBe('20px')

        expectText(root.querySelector('[aria-labelledby="event-speakers"] p')!, 14, 20)
        expectText(root.querySelector('[aria-labelledby="event-venue"] p')!, 14, 20)
        expectText(root.querySelector('[data-event-metadata] time')!, 14, 20)

        const hero = root.querySelector('h1')!
        const heroStyle = getComputedStyle(hero)
        const heroSize = Math.min(48, Math.max(28, width * 0.035))
        expect(heroStyle.fontFamily).toContain('Prata')
        expect(Number.parseFloat(heroStyle.fontSize)).toBeCloseTo(heroSize, 1)
        expect(Number.parseFloat(heroStyle.lineHeight)).toBeCloseTo(heroSize * 1.13, 1)
        expect(heroStyle.fontWeight).toBe('400')
        expect(Number.parseFloat(heroStyle.letterSpacing)).toBeCloseTo(heroSize * -0.035, 2)

        const calendar = hero.parentElement!.nextElementSibling!
        expect(getComputedStyle(calendar).display).toBe(width < 768 ? 'none' : 'grid')
        const [day, month, year] = calendar.children
        const dayStyle = getComputedStyle(day!)
        expect(dayStyle.fontFamily).toContain('Prata')
        expect(dayStyle.fontSize).toBe('64px')
        expect(dayStyle.lineHeight).toBe('64px')
        expect(dayStyle.fontWeight).toBe('400')

        for (const element of [month!, year!]) {
            const style = getComputedStyle(element)
            expect(style.fontSize).toBe('12px')
            expect(style.fontWeight).toBe('800')
            expect(style.textTransform).toBe('uppercase')
            expect(style.letterSpacing).toBe('1.44px')
        }

        expectText(root.querySelector('[data-event-lead]')!, 16, 25.6)
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(width)
        await view.unmount()
    },
)

it.each([null, []])(
    'не создаёт пустые секции и не возвращает строковую программу для %j',
    async (programmeItems) => {
        const view = await render(
            <EventDetails
                {...eventFixture({
                    body: '',
                    description: '',
                    programmeItems,
                    speakers: [],
                    venue: null,
                })}
                locale="en"
            />,
        )
        expect(view.container.querySelectorAll('h2')).toHaveLength(0)
        expect(view.container.querySelector('[data-event-lead]')).toBeNull()
    },
)

it.each(['ru', 'en'] as const)(
    'сохраняет текст и доступные действия панели записи на %s',
    async (locale: Locale) => {
        const t = getMessages(locale).booking
        await page.viewport(390, 1200)
        const booking = {
            availability: 'open' as const,
            available: 7,
            capacity: 100,
            locale,
            priceLabel: '4 900 ₽',
            registrationHref: `/${locale}/events/one/registration`,
        }
        const view = await render(<BookingPanel {...booking} />)
        expectText(view.getByText(t.perPerson).element(), 14, 20)
        expectText(view.getByText(t.updated).element(), 14, 20)
        expectText(view.getByText(`${t.honestSeats} ${t.paymentTime}`).element(), 14, 20)
        expectText(view.getByText(`7 ${t.seatsLeft}`).element(), 14, 20, 700)
        expect(
            view
                .getByRole('link', { name: t.register, exact: true })
                .element()
                .getAttribute('href'),
        ).toBe(booking.registrationHref)
        expect(
            view.getByRole('link', { name: t.registerColleagues }).element().getAttribute('href'),
        ).toBe(`${booking.registrationHref}?mode=group`)
        await view.unmount()

        const mobile = await render(<MobileBookingBar {...booking} />)
        expectText(mobile.getByText(booking.priceLabel).element(), 14, 20, 700)
        expectText(mobile.getByText(`7 ${t.seatsLeft} ${t.of} 100`).element(), 14, 20)
        expect(document.documentElement.scrollWidth).toBeLessThanOrEqual(390)
        await mobile.unmount()

        for (const availability of ['closed', 'soldOut'] as const) {
            const closed = await render(<BookingPanel {...booking} availability={availability} />)
            expect(
                closed.getByRole('link', { name: t.register, exact: true }).elements(),
            ).toHaveLength(0)
            expectText(closed.getByText(t.registrationClosed).element(), 14, 20, 700)
            await closed.unmount()
        }

        const scheduled = await render(<BookingPanel {...booking} availability="scheduled" />)
        await expect.element(scheduled.getByRole('button', { name: t.notOpen })).toBeDisabled()
        expectText(scheduled.getByText(t.opensAt).element(), 14, 20, 700)
        expect(
            scheduled.getByRole('link', { name: t.register, exact: true }).elements(),
        ).toHaveLength(0)
    },
)

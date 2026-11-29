import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it } from 'vitest'

import { eventArtworkVariant } from '#/modules/events/artwork-variant'
import { eventFixture } from '#/tests/fixtures/catalog/event'
import { EventCard } from '@/[locale]/(public)/(home)/_components/event-card'
import { EventDetails } from '@/[locale]/(public)/events/[id]/_components/event-details'

describe('серверное представление мероприятия', () => {
    it.each(['ru', 'en'] as const)('разделяет короткий и подробный тексты на %s', (locale) => {
        const event = eventFixture({
            title: 'Title <literal>',
            description: 'Lead <literal>',
            body: 'Body <literal>',
        })
        const html = renderToStaticMarkup(<EventDetails {...event} locale={locale} />)
        const header = html.slice(html.indexOf('<header'), html.indexOf('</header>'))
        expect(header.indexOf('data-event-classification')).toBeLessThan(header.indexOf('<h1'))
        expect(header.indexOf('<h1')).toBeLessThan(header.indexOf('data-event-lead'))
        expect(header.indexOf('data-event-lead')).toBeLessThan(
            header.indexOf('data-event-metadata'),
        )
        expect(header).toContain('Lead &lt;literal&gt;')
        expect(header).not.toContain('Body')
        expect(html.slice(html.indexOf('id="event-about"'))).toContain('Body &lt;literal&gt;')
        const card = renderToStaticMarkup(<EventCard event={event} locale={locale} />)
        expect(card).toContain('Lead &lt;literal&gt;')
        expect(card).not.toContain('Body')
    })

    it.each([
        { description: '', body: 'Only body', lead: false, about: true },
        { description: 'Only lead', body: '', lead: true, about: false },
        { description: '', body: '', lead: false, about: false },
    ])(
        'независимо скрывает пустые тексты: $lead / $about',
        ({ about, body, description, lead }) => {
            const html = renderToStaticMarkup(
                <EventDetails {...eventFixture({ body, description })} locale="en" />,
            )
            expect(html.includes('data-event-lead')).toBe(lead)
            expect(html.includes('id="event-about"')).toBe(about)
        },
    )

    it.each([
        {
            city: { code: 'city', name: 'City <literal>' },
            topic: { code: 'topic', name: 'Topic & test' },
            expected: 'City &lt;literal&gt; · Topic &amp; test',
        },
        { city: { code: 'city', name: 'City' }, topic: null, expected: 'City' },
        { city: null, topic: { code: 'topic', name: 'Topic' }, expected: 'Topic' },
        { city: null, topic: null, expected: null },
    ])(
        'использует готовую классификацию без лишних разделителей: $expected',
        ({ city, expected, topic }) => {
            const event = eventFixture({ city, topic })
            const card = renderToStaticMarkup(<EventCard event={event} locale="en" />)
            const match = /data-event-classification="">.*?<span[^>]*>(.*?)<\/span>/s.exec(card)
            expect(match?.[1] ?? null).toBe(expected)
            const details = renderToStaticMarkup(<EventDetails {...event} locale="en" />)
            expect(details.includes('data-event-classification')).toBe(expected !== null)
        },
    )

    it('выводит связанные тексты буквально, в исходном порядке, без fallback в браузере', () => {
        const event = eventFixture({
            speakers: [
                { sourceId: 'b', position: 0, name: '<Second>', bio: '& Biography' },
                { sourceId: 'a', position: 1, name: '', bio: '' },
            ],
            venue: { name: '', address: '<Address>' },
        })
        const html = renderToStaticMarkup(<EventDetails {...event} locale="en" />)
        expect(html).toContain('&lt;Second&gt;')
        expect(html).toContain('&amp; Biography')
        expect(html).toContain('&lt;Address&gt;')
        expect(html).not.toContain('Conference hall')
        expect(html.indexOf('&lt;Second&gt;')).toBeLessThan(
            html.indexOf('<h3 class="text-sm font-bold"></h3>'),
        )
        expect(html).not.toContain('bioEn')
    })

    it('использует один реальный рисунок карточки и деталей для полного строкового ID', () => {
        for (const sourceId of [
            '001',
            '1',
            'bitrix:event:one',
            'event-😀',
            '100000000000000000000000000001',
        ]) {
            const event = eventFixture({ sourceId })
            const card = renderToStaticMarkup(<EventCard event={event} locale="ru" />)
            const details = renderToStaticMarkup(<EventDetails {...event} locale="en" />)
            const artwork = (html: string) =>
                /<svg[^>]*data-event-artwork=""[^>]*>.*?<\/svg>/s.exec(html)?.[0]
            expect(artwork(card)).toBeDefined()
            expect(artwork(details)).toBe(artwork(card))
            expect(details).toContain(
                `--event-artwork-color:${eventArtworkVariant(sourceId).color}`,
            )
            expect(details).not.toContain('bg-[#20211d]/75')
            expect(eventArtworkVariant(sourceId)).toStrictEqual(eventArtworkVariant(sourceId))
        }

        expect(eventArtworkVariant('001')).not.toStrictEqual(eventArtworkVariant('1'))
    })
})

import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it } from 'vitest'

import { EventProgramme } from '@/[locale]/(public)/events/[id]/_components/event-programme'

const context = {
    locale: 'ru' as const,
    startsAt: '2030-01-01T10:00:00+03:00',
    timezone: 'Europe/Moscow',
}
const item = {
    id: 'talk',
    startsAt: context.startsAt,
    title: '10:00: <Доклад> & вопросы',
    description: 'Описание\nБез разбора',
}

describe('отображение структурированной программы', () => {
    it('выводит готовые поля буквально и экранирует HTML', () => {
        const html = renderToStaticMarkup(<EventProgramme {...context} items={[item]} />)
        expect(html.match(/<li\b/g)).toHaveLength(1)
        expect(html).toContain('dateTime="2030-01-01T10:00:00+03:00"')
        expect(html).toContain('10:00: &lt;Доклад&gt; &amp; вопросы</strong>')
        expect(html).toContain('Описание\nБез разбора</p>')
    })

    it.each([null, ''])('не создаёт пустой абзац для описания %s', (description) => {
        const html = renderToStaticMarkup(
            <EventProgramme {...context} items={[{ ...item, description }]} />,
        )
        expect(html).not.toContain('<p')
    })

    it('не сортирует редакторский список по моментам времени', () => {
        const html = renderToStaticMarkup(
            <EventProgramme
                {...context}
                items={[
                    { ...item, id: 'late', title: 'Later first', startsAt: '2030-01-01T12:00:00Z' },
                    {
                        ...item,
                        id: 'early',
                        title: 'Earlier second',
                        startsAt: '2030-01-01T09:00:00Z',
                    },
                ]}
            />,
        )
        expect(html.indexOf('Later first')).toBeLessThan(html.indexOf('Earlier second'))
        expect(html).toContain('>15:00</time>')
        expect(html).toContain('>12:00</time>')
    })

    it.each(['ru', 'en'] as const)('показывает местную дату другого дня на %s', (locale) => {
        const html = renderToStaticMarkup(
            <EventProgramme
                {...context}
                locale={locale}
                items={[{ ...item, startsAt: '2030-01-01T23:30:00Z' }]}
            />,
        )
        expect(html).toContain('02:30')
        expect(html).toContain(locale === 'en' ? 'Jan 2, 2030' : '2 янв. 2030')
    })
})

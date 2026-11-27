import { renderToStaticMarkup } from 'react-dom/server'
import { describe, expect, it } from 'vitest'

import { EventProgramme } from '@/events/[id]/_components/event-programme'

describe('отображение текстовой программы', () => {
    it('выделяет время и название, связывает пояснение с нужным пунктом', () => {
        const html = renderToStaticMarkup(
            <EventProgramme
                programme={
                    '10:00 \u2014 Открытие\nГлавный доклад\n11:30 \u2014 Практика\nРазбор примеров'
                }
            />,
        )

        expect(html.match(/<li\b/g)).toHaveLength(2)
        expect(html).toContain('dateTime="10:00"')
        expect(html).toContain('>Открытие</strong>')
        expect(html).toMatch(/<li\b[^>]*>[\s\S]*?Главный доклад<\/p><\/div><\/li>/)
        expect(html).toContain('>Практика</strong>')
        expect(html).toContain('>Разбор примеров</p>')
    })

    it.each([' \u2014 ', ' \u2013 ', ' - ', ' '])(
        'читает разделитель %s без изменения названия',
        (separator) => {
            const html = renderToStaticMarkup(
                <EventProgramme programme={`09:30${separator}Встреча: вопросы и ответы`} />,
            )

            expect(html).toContain('dateTime="09:30"')
            expect(html).toContain('>Встреча: вопросы и ответы</strong>')
        },
    )

    it('сохраняет свободный текст, если расписания с временем нет', () => {
        const programme = 'Программа без перевода\nДетали появятся позже'
        const html = renderToStaticMarkup(<EventProgramme programme={programme} />)

        expect(html).toContain(programme)
        expect(html).not.toContain('<ol>')
        expect(html).not.toContain('<time')
    })

    it('сохраняет вводный текст и не принимает неверное время за пункт расписания', () => {
        const html = renderToStaticMarkup(
            <EventProgramme
                programme={'Вводная часть\n29:00 Дополнительная информация\n18:00 - Доклад'}
            />,
        )

        expect(html).toContain('Вводная часть\n29:00 Дополнительная информация')
        expect(html.match(/<li\b/g)).toHaveLength(1)
        expect(html).toContain('dateTime="18:00"')
    })
})

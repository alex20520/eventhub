import type { Meta, StoryObj } from '@storybook/nextjs-vite'

import { TypographyPreset } from '@repo/core/typography'

const meta = {
    title: 'core/Typography/Presets',
    parameters: {
        layout: 'fullscreen',
        docs: {
            description: {
                component:
                    'Предложение для проверки. Пресеты подключаются явно: as задаёт HTML-тег, preset задаёт оформление. Текущий Typography и страницы приложения не изменены. typeset-event оформляет только свой контейнер и его содержимое.',
            },
        },
        viewport: {
            options: {
                mobile: {
                    name: 'Мобильный · 390 px',
                    styles: { width: '390px', height: '844px' },
                    type: 'mobile',
                },
                desktop: {
                    name: 'Десктоп · 1440 px',
                    styles: { width: '1440px', height: '1000px' },
                    type: 'desktop',
                },
            },
        },
    },
} satisfies Meta

export default meta

type Story = StoryObj<typeof meta>

export const Preview: Story = {
    name: 'Общий предпросмотр',
    render: () => (
        <main className={`
            mx-auto max-w-5xl space-y-10 p-5 text-foreground
            md:p-12
        `}>
            <header className="space-y-4">
                <TypographyPreset as="h1" preset="page-title">
                    Архитектура городских событий
                </TypographyPreset>
                <TypographyPreset as="p" className="max-w-prose" preset="body">
                    Предлагаемые пресеты EventHub. Заголовок страницы: Prata 32–52 px; раздела: 20
                    px на мобильном и 22 px от 768 px. Данные и подписи: Manrope 14/20; таблица:
                    12/18; описание: 16/26.
                </TypographyPreset>
            </header>

            <section aria-labelledby="preset-details" className="space-y-5 border-t pt-6">
                <TypographyPreset as="h2" id="preset-details" preset="section-title">
                    Данные события
                </TypographyPreset>
                <dl className={`
                    grid gap-5
                    md:grid-cols-2
                `}>
                    <div className="space-y-1">
                        <TypographyPreset as="dt" preset="label">
                            Когда
                        </TypographyPreset>
                        <TypographyPreset as="dd" preset="body">
                            12 декабря 2026, 19:00
                        </TypographyPreset>
                    </div>
                    <div className="space-y-1">
                        <TypographyPreset as="dt" preset="label">
                            Где
                        </TypographyPreset>
                        <TypographyPreset as="dd" preset="body">
                            Москва, Дом культуры «Рассвет»
                        </TypographyPreset>
                    </div>
                    <div className={`
                        space-y-1
                        md:col-span-2
                    `}>
                        <TypographyPreset as="dt" preset="label">
                            Идентификатор записи
                        </TypographyPreset>
                        <TypographyPreset as="dd" preset="body">
                            <TypographyPreset as="code" preset="technical-value">
                                019b1000-0000-7000-8000-000000000003
                            </TypographyPreset>
                        </TypographyPreset>
                    </div>
                </dl>
            </section>

            <section aria-labelledby="preset-table" className="space-y-5 border-t pt-6">
                <TypographyPreset as="h2" id="preset-table" preset="section-title">
                    Участники
                </TypographyPreset>
                <div className="overflow-x-auto">
                    <table className="w-full text-left">
                        <caption className="sr-only">Пример строки таблицы участников</caption>
                        <thead>
                            <tr className="border-b">
                                <TypographyPreset
                                    as="th"
                                    className="pr-4 pb-3 font-bold"
                                    preset="table-cell"
                                    scope="col"
                                >
                                    Участник
                                </TypographyPreset>
                                <TypographyPreset
                                    as="th"
                                    className="pr-4 pb-3 font-bold"
                                    preset="table-cell"
                                    scope="col"
                                >
                                    Статус
                                </TypographyPreset>
                                <TypographyPreset
                                    as="th"
                                    className="pb-3 font-bold"
                                    preset="table-cell"
                                    scope="col"
                                >
                                    Запись
                                </TypographyPreset>
                            </tr>
                        </thead>
                        <tbody>
                            <tr className="border-b align-top">
                                <TypographyPreset as="td" className="py-3 pr-4" preset="table-cell">
                                    Анна Волкова
                                </TypographyPreset>
                                <TypographyPreset as="td" className="py-3 pr-4" preset="table-cell">
                                    Подтверждена
                                </TypographyPreset>
                                <TypographyPreset as="td" className="py-3" preset="table-cell">
                                    <TypographyPreset as="code" preset="technical-value">
                                        019b1000-0000-7000-8000-000000000003
                                    </TypographyPreset>
                                </TypographyPreset>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section aria-labelledby="preset-description" className="space-y-5 border-t pt-6">
                <TypographyPreset as="h2" id="preset-description" preset="section-title">
                    Описание события
                </TypographyPreset>
                <TypographyPreset
                    as="article"
                    aria-label="Пример длинного описания"
                    preset="typeset-event"
                >
                    <p>
                        Как устроить встречу, после которой люди захотят вернуться? Обсудим, как
                        городские пространства меняются благодаря небольшим инициативам, и разберём
                        примеры событий, которые собирают соседей вместе.
                    </p>
                    <p>
                        Встреча подойдёт{' '}
                        <strong>организаторам, архитекторам и жителям города</strong>. Специальная
                        подготовка не нужна: достаточно интереса к месту, в котором вы живёте.
                    </p>
                    <h2>Что будет на встрече</h2>
                    <ul>
                        <li>Короткие выступления о городских сообществах.</li>
                        <li>Разбор площадки и обсуждение доступности для участников.</li>
                        <li>Практическая работа в небольших группах.</li>
                    </ul>
                    <h3>Как подготовиться</h3>
                    <p>
                        Возьмите блокнот и пример места, о котором хотите поговорить. Запишите
                        вопрос для обсуждения и прочитайте{' '}
                        <a href="#preset-details">данные события</a>.
                    </p>
                    <blockquote>Хорошее событие начинается с внимания к людям и месту.</blockquote>
                    <p>
                        При обращении к организатору укажите номер записи:{' '}
                        <TypographyPreset as="code" preset="technical-value">
                            019b1000-0000-7000-8000-000000000003
                        </TypographyPreset>
                        .
                    </p>
                </TypographyPreset>
                <TypographyPreset as="p" preset="body">
                    Этот текст за пределами typeset-event сохраняет размер 14/20.
                </TypographyPreset>
            </section>
        </main>
    ),
}

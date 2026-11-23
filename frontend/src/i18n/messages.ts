export type Locale = 'en' | 'ru'

export const locales: Locale[] = ['ru', 'en']
export const defaultLocale: Locale = 'ru'

export const localeCookieName = 'eventhub_locale'

export function isLocale(value: string | null | undefined): value is Locale {
    return value === 'ru' || value === 'en'
}

export const messages = {
    ru: {
        metadata: {
            siteDescription: 'EventHub. События, к которым хочется приходить.',
            eventTitle: 'Мероприятие',
            eventDescription: 'Сведения о мероприятии EventHub.',
            afficheDescription: 'Каталог мероприятий EventHub.',
            cabinetDescription: 'Личный кабинет участника EventHub.',
        },
        shell: {
            affiche: 'Афиша',
            afficheStub: 'Афиша появится на следующем этапе',
            myEvents: 'Мои события',
            myEventsStub: 'Личный кабинет появится на следующем этапе',
            navigation: 'Основная навигация',
            menu: 'Меню',
            language: 'Язык интерфейса',
            openCabinet: 'Открыть личный кабинет',
            themeToDark: 'Включить тёмную тему',
            themeToLight: 'Включить светлую тему',
        },
        event: {
            about: 'О мероприятии',
            capacity: 'Вместимость',
            facts: 'Дата и вместимость',
            loading: 'Загрузка мероприятия…',
            skip: 'Перейти к содержимому',
            speakers: 'Спикеры',
            startsAt: 'Начало мероприятия',
            venue: 'Площадка',
        },
        notFound: {
            affiche: 'Афиша',
            cabinet: 'Мои события',
            text: 'Ссылка могла устареть. Ваши записи сохранены. Вернитесь в афишу.',
            title: 'Мероприятие не найдено',
        },
        error: {
            requestId: 'ID запроса',
            retry: 'Повторить',
            text: 'Запись не создавалась повторно. Попробуйте обновить данные; если ошибка останется, сообщите ID запроса поддержке.',
            title: 'Не удалось загрузить мероприятие',
        },
        booking: {
            freeEntry: 'вход свободный',
            honestSeats: 'Остаток учитывает подтверждённые записи и активные 15-минутные резервы.',
            of: 'из',
            participation: 'Участие',
            perPerson: 'за одного участника',
            register: 'Записаться',
            registerColleagues: 'Записать коллег',
            seatsOut: 'Мест нет',
            seatsLeft: 'свободно',
            soldOutText: 'Свободных мест не осталось. Существующие записи сохранены.',
            updated: 'обновлено только что',
            registrationClosed: 'Запись завершена',
            registrationClosedText:
                'Существующие записи сохранены. Новые появятся после исправления вместимости организатором.',
        },
        status: {
            place: 'Место',
            payment: 'Оплата',
            states: {
                bookingCancelled: 'Запись отменена',
                bookingExpired: 'Бронь истекла',
                bookingFree: 'Запись подтверждена',
                bookingPending: 'Ожидает оплаты',
                bookingProcessing: 'Подтверждаем оплату',
                placeConfirmed: 'Место подтверждено',
                paymentNoRefund: 'Без возврата',
                paymentPaid: 'Оплата принята',
                paymentRefunded: 'Оплата возвращена',
                paymentRefundPending: 'Возврат в процессе',
            },
            details: {
                holdUntil: 'Место зарезервировано до {time}',
                processingResult: 'Можно закрыть страницу; результат появится в кабинете',
                expiredText: 'Место освобождено; поздняя оплата будет восстановлена или возвращена',
                cancelledText: 'Отменено {date} · {moneyResult}',
                noRefundText: 'Отмена менее чем за 24 часа до начала',
                refundPendingText:
                    'Поздняя оплата без свободного места · возврат запущен автоматически',
                refundedText: 'Сумма вернётся тем же способом',
                freeText: 'Подтверждение отправлено на email участника',
            },
        },
    },
    en: {
        metadata: {
            siteDescription: 'EventHub. Events worth attending.',
            eventTitle: 'Event',
            eventDescription: 'Event details on EventHub.',
            afficheDescription: 'Browse events on EventHub.',
            cabinetDescription: 'Your participant account on EventHub.',
        },
        shell: {
            affiche: 'Events',
            afficheStub: 'The catalogue arrives in a later milestone',
            myEvents: 'My events',
            myEventsStub: 'The participant cabinet arrives in a later milestone',
            navigation: 'Main navigation',
            menu: 'Menu',
            language: 'Interface language',
            openCabinet: 'Open your account',
            themeToDark: 'Switch to dark theme',
            themeToLight: 'Switch to light theme',
        },
        event: {
            about: 'About',
            capacity: 'Capacity',
            facts: 'Date & capacity',
            loading: 'Loading event…',
            skip: 'Skip to content',
            speakers: 'Speakers',
            startsAt: 'Starts at',
            venue: 'Venue',
        },
        notFound: {
            affiche: 'Events',
            cabinet: 'My events',
            text: 'The link may be outdated. Return to the catalogue; your registrations are safe.',
            title: 'Event not found',
        },
        error: {
            requestId: 'Request ID',
            retry: 'Retry',
            text: 'No duplicate registration was created. Retry; if the error remains, share the request ID with support.',
            title: 'Could not load the event',
        },
        booking: {
            freeEntry: 'free entry',
            honestSeats:
                'Availability includes confirmed registrations and active 15-minute holds.',
            of: 'of',
            participation: 'Booking',
            perPerson: 'per participant',
            register: 'Register',
            registerColleagues: 'Register colleagues',
            seatsOut: 'Sold out',
            seatsLeft: 'left',
            soldOutText: 'No seats left. Existing registrations are preserved.',
            updated: 'updated just now',
            registrationClosed: 'Registration closed',
            registrationClosedText:
                'Existing registrations are preserved. New ones open after the organiser fixes capacity.',
        },
        status: {
            place: 'Seat',
            payment: 'Payment',
            states: {
                bookingCancelled: 'Registration cancelled',
                bookingExpired: 'Hold expired',
                bookingFree: 'Registration confirmed',
                bookingPending: 'Awaiting payment',
                bookingProcessing: 'Confirming payment',
                placeConfirmed: 'Seat confirmed',
                paymentNoRefund: 'No refund',
                paymentPaid: 'Payment received',
                paymentRefunded: 'Payment refunded',
                paymentRefundPending: 'Refund in progress',
            },
            details: {
                holdUntil: 'The seat is reserved until {time}',
                processingResult: 'You can close this page; the result will appear in your account',
                expiredText: 'The seat was released; a late payment will be restored or refunded',
                cancelledText: 'Cancelled {date} · {moneyResult}',
                noRefundText: 'Cancellation less than 24 hours before start',
                refundPendingText:
                    'Late payment without a free seat · refund started automatically',
                refundedText: 'The amount will return via the same method',
                freeText: 'Confirmation sent to the participant’s email',
            },
        },
    },
} as const

type Stringify<T> = {
    [K in keyof T]: T[K] extends string ? string : Stringify<T[K]>
}

export type Messages = Stringify<(typeof messages)['ru']>

export function getMessages(locale: Locale) {
    return messages[locale]
}

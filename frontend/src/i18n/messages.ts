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
        catalog: {
            eyebrow: 'Мероприятия по всей стране',
            meet: 'Встречайтесь.',
            share: 'Делитесь.',
            create: 'Создавайте.',
            intro: 'Митапы, воркшопы и конференции без лишних формальностей. Выберите событие. Место будет действительно вашим.',
            found: 'Найдено',
            emptyHint:
                'По этим параметрам событий нет. Попробуйте убрать часть фильтров или выбрать другие даты.',
            searchPlaceholder: 'Название или описание',
            empty: 'Мероприятия не найдены',
            reset: 'Сбросить фильтры',
            error: 'Не удалось загрузить афишу',
            loading: 'Загрузка афиши…',
            search: 'Поиск',
            city: 'Город',
            topic: 'Тема',
            from: 'С даты',
            to: 'По дату',
            availableOnly: 'Только со свободными местами',
            apply: 'Найти',
            previous: 'Назад',
            next: 'Далее',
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
            programme: 'Программа',
            unpublished: 'Мероприятие снято с публикации',
            unpublishedText:
                'Новые записи закрыты. Если у вас уже есть билет, откройте его в личном кабинете. Запись и оплата сохранены.',
            breadcrumb: 'Навигационная цепочка',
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
            free: 'Бесплатно',
            notOpen: 'Запись ещё не открыта',
            opensAt: 'Открытие записи',
            closedText: 'Существующие записи сохранены. Новая запись закрыта.',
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
        catalog: {
            eyebrow: 'Events across the country',
            meet: 'Meet.',
            share: 'Share.',
            create: 'Create.',
            intro: 'Meetups, workshops and conferences without the fuss. Choose an event. Your seat really will be yours.',
            found: 'Found',
            emptyHint: 'No events match these settings. Remove a filter or choose other dates.',
            searchPlaceholder: 'Title or description',
            empty: 'No events found',
            reset: 'Clear filters',
            error: 'Could not load events',
            loading: 'Loading events…',
            search: 'Search',
            city: 'City',
            topic: 'Topic',
            from: 'From date',
            to: 'To date',
            availableOnly: 'Only events with free seats',
            apply: 'Find events',
            previous: 'Previous',
            next: 'Next',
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
            programme: 'Programme',
            unpublished: 'This event is no longer published',
            unpublishedText:
                'New registrations are closed. If you already have a ticket, open it in your account. Your registration and payment are preserved.',
            breadcrumb: 'Breadcrumb',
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
            free: 'Free',
            notOpen: 'Registration not open',
            opensAt: 'Registration opens',
            closedText: 'Existing registrations are preserved. New registrations are closed.',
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

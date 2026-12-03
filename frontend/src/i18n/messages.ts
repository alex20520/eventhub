export type Locale = 'en' | 'ru'

export const locales: Locale[] = ['ru', 'en']
export const defaultLocale: Locale = 'ru'

export const localeCookieName = 'eventhub_locale'

export function isLocale(value: string | null | undefined): value is Locale {
    return value === 'ru' || value === 'en'
}

export const messages = {
    ru: {
        paymentResult: {
            title: 'Результат заявки',
            open: 'Открыть результат заявки',
            loading: 'Загружаем текущее состояние заявки…',
            failed: 'Не удалось прочитать результат заявки. Обновите данные.',
            unavailable: 'Заявка недоступна.',
            refresh: 'Обновить результат',
            openCheckout: 'Открыть страницу оплаты заявки',
            paymentId: 'Идентификатор попытки оплаты',
            paymentMissing: 'Попыток оплаты пока нет.',
            paymentCreated: 'Попытка оплаты создаётся.',
            paymentUncertain: 'Результат попытки оплаты пока неизвестен.',
            paymentPending: 'Попытка ожидает оплаты.',
            paymentSucceeded: 'Списание подтверждено сервером.',
            paymentFailed: 'Попытка оплаты отклонена.',
            paymentExpired: 'Срок попытки оплаты истёк.',
            paymentApplying:
                'Результат оплаты ещё применяется. Состояние каждого места показано отдельно.',
            paymentAccounted: 'Оплата учтена сервером.',
            expiredHint:
                'Сервер сообщил об истечении брони. После обработки оплаты результат может измениться. Обновите данные, чтобы узнать текущее состояние.',
            refundPending: 'Возврат денег выполняется. Завершение ещё не подтверждено сервером.',
            refundPendingTotal: 'Выполняющиеся возвраты по этой попытке оплаты',
            refundCompletedTotal: 'Завершённые возвраты по этой попытке оплаты',
            refundCompleted: 'Возврат денег завершён по данным сервера.',
            refundOperations: 'Операции возврата доли места',
            refundId: 'Идентификатор возврата',
            refundReasons: {
                cancelled_share: 'Возврат доли отменённого места',
                late_capture_unrestored: 'Возврат за невосстановленные места после поздней оплаты',
                capture_after_start:
                    'Возврат оплаты, списанной после наступления начала мероприятия',
                excess_payment: 'Возврат избыточной оплаты',
            },
            emailHint:
                'Доставка письма может занять время. Состояние места показано по данным сервера и не зависит от получения письма.',
        },
        checkout: {
            title: 'Оплата заявки',
            participants: 'Оставшиеся участники',
            seatPrice: 'Сохранённая цена места',
            total: 'Общая сумма заявки',
            currency: 'Валюта',
            snapshotHint: 'Цены сохранены при записи и не зависят от текущей цены мероприятия.',
            empty: 'В заявке нет оставшихся участников.',
            cancelled: 'Все места в этой заявке отменены.',
            loading: 'Загружаем состав и сумму заявки…',
            failed: 'Не удалось загрузить актуальные данные заявки. Повторите загрузку.',
            unavailable: 'Заявка недоступна.',
            retry: 'Повторить загрузку',
            deadline: 'Срок брони',
            remaining: 'Осталось времени',
            deadlineReached:
                'Время брони по часам устройства закончилось. Результат заявки и оплаты определяется сервером.',
            continuePayment: 'Продолжить оплату',
            pay: 'Оплатить всю заявку',
            retryPayment: 'Начать новую попытку оплаты',
            recoverPayment: 'Восстановить попытку оплаты',
            paymentLoading: 'Проверяем заявку и запрашиваем общую оплату…',
            paymentUnknown:
                'Результат попытки оплаты пока неизвестен. Восстановите исходную операцию с прежним ключом.',
            paymentRejected:
                'Шлюз окончательно отклонил попытку. Если сервер разрешает оплату, можно явно начать новую попытку в пределах исходной брони.',
            paymentWaiting: 'Результат оплаты обрабатывается сервером. Обновите данные заявки.',
            paymentUnavailable:
                'Сейчас продолжить оплату нельзя. Проверьте актуальные данные заявки.',
            paymentConflict:
                'Ключ оплаты связан с другой операцией. Новая попытка автоматически не создаётся.',
        },
        cabinet: {
            title: 'Мои события',
            eyebrow: 'Личный кабинет',
            viewDetails: 'Подробнее о записи',
            openEvent: 'Открыть мероприятие',
            intro: 'Здесь доступны ваши места и заявки, оформленные вами.',
            registration: 'Место участника',
            group: 'Групповая заявка',
            wholeGroup: 'Вся заявка',
            actions: {
                title: 'Доступные действия',
                payerOnly: 'Общую оплату заявки может продолжить только её автор.',
                payReasons: {
                    free: 'Оплата заявки не требуется.',
                    hold_expired: 'Срок брони истёк. Продолжить оплату нельзя.',
                    no_pending_seats: 'В заявке нет мест, ожидающих оплаты.',
                    payment_already_accounted: 'Оплата заявки уже учтена.',
                    awaiting_reconciliation:
                        'Результат предыдущей оплаты ещё сверяется. Дождитесь сверки перед продолжением оплаты.',
                    unavailable: 'Продолжение оплаты сейчас недоступно. Обновите данные.',
                },
                cancelReasons: {
                    cancelled: 'Место уже отменено.',
                    expired: 'Срок брони места истёк. Отмена недоступна.',
                    cancellation_closed: 'Срок отмены места завершён.',
                    unavailable: 'Отмена сейчас недоступна. Обновите данные.',
                },
            },
            reschedule: {
                title: 'Мероприятие перенесено',
                previous: 'Прежнее начало',
                next: 'Новое начало после переноса',
                conditions:
                    'Сроки новой отмены определяет актуальная дата мероприятия. Окончательные условия проверяет сервер.',
            },
            cancellationPreview: {
                open: 'Отменить место',
                title: 'Отмена места участника',
                description: 'Проверьте выбранное место и последствия отмены до подтверждения.',
                loading: 'Проверяем место и условия отмены…',
                ready: 'Условия отмены загружены. Проверьте последствия перед подтверждением.',
                failed: 'Не удалось проверить условия отмены. Повторите загрузку.',
                missing: 'Сервер не предоставил прогноз возврата. Подтверждение недоступно.',
                cutoff: 'Отмена доступна до',
                release:
                    'После принятия отмены освободится только это место. Остальные места заявки сохранятся.',
                forecast: 'Серверный прогноз возврата',
                outcomes: {
                    not_required: 'Возврат не требуется: для этого места нет учтённой оплаты.',
                    full_refund:
                        'Прогнозируется полный возврат оплаченной доли этого места. Зачисление может занять время.',
                    no_refund: 'Место будет отменено без возврата оплаты.',
                    awaiting_reconciliation:
                        'Оплата ещё сверяется. Отмена освободит место, но списание и окончательная сумма возврата пока неизвестны.',
                },
                payer: 'Возможный возврат получит плательщик заявки. Возврат относится только к доле выбранного места.',
                provisional:
                    'Это прогноз на момент чтения. При отправке отмены сервер повторно проверит условия; они могут измениться.',
                acknowledge:
                    'Я понимаю, чьё место освободится, и ознакомился с прогнозом возврата.',
                confirm: 'Подтвердить отмену места',
                keep: 'Сохранить место и закрыть',
            },
            cancellationResult: {
                announcement: 'Состояние отмены места',
                open: 'Результат отмены',
                description:
                    'Состояние отмены и сведения о месте. При неизвестном исходе повтор требует отдельного действия.',
                close: 'Закрыть',
                submitting: 'Отправляем отмену места…',
                accepted: 'Сервер принял отмену: место отменено.',
                rejected: 'Сервер отклонил отмену места.',
                unknown:
                    'Результат отмены неизвестен. Обновите сведения о месте или явно повторите исходную отмену с тем же ключом. Автоматического повтора нет.',
                storageUnavailable:
                    'Восстановление после перезагрузки недоступно: хранилище вкладки не работает. Повтор исходной отмены сохранится только в открытом представлении.',
                keyConflict:
                    'Ключ операции уже использован для другой команды. Новый ключ автоматически не создаётся. Обновите сведения о месте.',
                rateLimited:
                    'Сервер ограничил частоту запросов. Повтор исходной отмены доступен только по вашему действию.',
                retryAfter: 'Повтор доступен после:',
                retryOperation: 'Повторить исходную отмену',
                requestId: 'Номер запроса',
                financial: 'Результат обработки денег',
                outcomes: {
                    not_required: 'Возврат не требуется по данным сервера.',
                    awaiting_reconciliation:
                        'Место отменено. Оплата ещё сверяется, окончательная сумма возврата неизвестна.',
                    no_refund: 'Место отменено без возврата оплаты.',
                    refund_pending:
                        'Возврат оплаченной доли места обрабатывается. Зачисление может занять время.',
                    refunded: 'Возврат оплаченной доли места выполнен.',
                    refund_failed: 'Возврат завершился ошибкой. Место остаётся отменённым.',
                },
                refundStatuses: {
                    reserved: 'Возврат запланирован',
                    uncertain: 'Результат возврата уточняется',
                    succeeded: 'Возврат выполнен',
                    failed: 'Ошибка возврата',
                },
                refreshing: 'Обновляем сведения о месте…',
                refreshFailed:
                    'Не удалось обновить сведения о месте. Повторите чтение, чтобы проверить его состояние.',
            },
            cancellationSnapshot: {
                title: 'Сохранённая отмена',
                cancelledAt: 'Отмена принята',
                eventStart: 'Начало мероприятия при отмене',
                window: 'Интервал до начала при отмене',
                windows: {
                    at_or_before_24h: 'Не меньше 24 часов',
                    less_than_24h: 'Меньше 24 часов',
                },
                explanation:
                    'Перенос не меняет основание прежней отмены и не обещает новый возврат. Текущий результат обработки денег показан отдельно.',
            },
            eventDetails: {
                title: 'Мероприятие',
                startsAt: 'Начало',
                endsAt: 'Окончание',
                timezone: 'Часовой пояс мероприятия',
                unpublishedText:
                    'Снятие с публикации не меняет статус места, оплаты или возврата. Доступ к полным сведениям проверяется при открытии мероприятия.',
            },
            groupDetails: {
                total: 'Сумма оставшихся мест',
                participants: 'Участники заявки',
                refresh: 'Обновить данные заявки',
                refreshing: 'Обновляем данные заявки…',
                updated: 'Данные заявки обновлены.',
            },
            unavailable: 'Запись недоступна',
            failed: 'Не удалось загрузить записи. Повторите попытку позже.',
            refreshFailed:
                'Не удалось обновить записи. Показаны последние загруженные данные, они могут быть устаревшими.',
            retryRead: 'Повторить загрузку',
            refreshing: 'Обновляем список…',
            navigation: 'Навигация кабинета',
            back: 'В кабинет',
            loading: 'Загружаем ваши события…',
            emptyCurrentTitle: 'У вас пока нет предстоящих событий',
            emptyPastTitle: 'У вас пока нет прошедших событий',
            emptyCurrentDescription:
                'Здесь появятся предстоящие события, на которые вы записались с подтверждённым email, и места, оформленные вами.',
            emptyPastDescription:
                'Здесь появятся прошедшие события, на которые вы записались с подтверждённым email, и места, оформленные вами.',
            viewPast: 'Прошедшие события',
            viewCurrent: 'Предстоящие события',
            emptyPage:
                'На этой странице нет записей. В этом разделе есть события на других страницах.',
            firstPage: 'На первую страницу',
            periodNavigation: 'Разделы событий',
            pagination: 'Страницы событий',
            previousPage: 'Предыдущая страница',
            nextPage: 'Следующая страница',
            pagePosition: 'Страница {page} из {pages}',
            place: {
                participant: 'Участник',
                price: 'Стоимость места при оформлении',
                refund: 'Возврат',
                refresh: 'Обновить данные места',
                refreshing: 'Обновляем данные места…',
                updated: 'Данные места обновлены.',
                paymentNotRequired: 'Оплата не требуется',
                paymentUnknown: 'Нет сведений о платеже. Это не подтверждает отсутствие списания.',
                paymentFailed: 'Попытка оплаты неуспешна',
                paymentExpired: 'Срок попытки оплаты истёк',
                paymentShare: 'Суммы оплаты относятся только к этому месту.',
                reconciliation: 'Проверяем результат оплаты. Итог ещё не установлен.',
                refundUnknown:
                    'Нет сведений о возврате. Итог может измениться после сверки оплаты.',
                refundNotRequired: 'Возврат не требуется',
                refundFailed: 'Не удалось выполнить возврат',
                refundPayer:
                    'Возврат относится только к этому месту и направляется плательщику заявки.',
            },
        },
        auth: {
            eyebrow: 'Вход без пароля',
            title: 'Ваши события в одном месте',
            intro: 'Укажите email, использованный при записи. Аккаунт заранее создавать не нужно.',
            email: 'Электронная почта',
            emailRequired: 'Укажите email.',
            emailInvalid: 'Укажите корректный email длиной не более 254 символов.',
            sendCode: 'Получить код',
            codeRequestForbidden: 'Сервер отклонил запрос. Письмо с новым кодом не отправлено.',
            submitting: 'Запрашиваем код…',
            rateLimited: 'Слишком много запросов. Повторите отправку позже.',
            retryAfter: 'Повторите запрос не раньше чем через {seconds} сек.',
            networkError:
                'Не удалось получить ответ сервера. Запрос мог быть принят. Если код уже пришёл, перейдите к его вводу или явно повторите запрос.',
            continueWithCode: 'У меня уже есть код',
            codeTitle: 'Введите код из письма',
            accepted: 'Запрос кода принят в обработку. Доставка письма может занять время.',
            codeHint: 'Для продолжения нужен шестизначный код для указанного email.',
            notAuthenticated: 'Вход будет выполнен только после проверки кода.',
            code: 'Шестизначный код',
            codeRequired: 'Введите код из шести цифр.',
            codeInvalid: 'Код должен состоять ровно из шести цифр.',
            verifyCode: 'Войти',
            verifying: 'Проверяем код…',
            verificationError:
                'Код неверен или больше не действует. Проверьте последний полученный код или запросите новый.',
            verificationUnavailable:
                'Не удалось подтвердить вход. Проверьте соединение и повторите попытку или запросите новый код.',
            resendCode: 'Запросить новый код',
            resending: 'Запрашиваем новый код…',
            changeEmail: 'Изменить email',
            signedInTitle: 'Вход выполнен',
            signedIn: 'Сервер подтвердил ваш email. Можно продолжить работу.',
            checkingSession: 'Проверяем сессию…',
            sessionChanged: 'Сессия изменилась. Обновите страницу для текущего аккаунта.',
            refreshSession: 'Обновить страницу',
            sessionExpired:
                'Для продолжения войдите снова. Незавершённые действия не отправлены автоматически.',
            sessionUnavailable:
                'Не удалось проверить сессию. Защищённые действия недоступны. Попробуйте войти снова.',
            signOut: 'Выйти',
            signedOut: 'Вы вышли. Для продолжения войдите снова.',
            revokeUnconfirmed:
                'Доступ в этой вкладке закрыт, сохранённые данные удалены. Не удалось подтвердить отзыв сессии на сервере. Для продолжения войдите снова.',
            continue: 'Продолжить',
            privacy:
                'Подтверждение email даёт доступ только к связанным с ним записям. Представитель дополнительно видит созданные им записи коллег.',
        },
        registration: {
            title: 'Запись на мероприятие',
            backToEvent: 'К мероприятию',
            mode: 'Кого записываем',
            self: 'Для себя',
            group: 'Для коллег или группы',
            groupHint:
                'Укажите от 1 до 5 участников. Вам не обязательно занимать место. Коллегам не нужны предварительные аккаунты.',
            selfHint: 'Для индивидуальной записи укажите имя и email одного участника.',
            selfUnavailable: 'Чтобы выбрать «Для себя», оставьте одного участника.',
            participant: 'Участник {number}',
            count: 'Участников: {count} из 5',
            name: 'Имя',
            email: 'Email',
            nameRequired: 'Введите имя участника.',
            nameInvalid: 'Укажите имя длиной не более 200 символов без нулевых байтов.',
            emailRequired: 'Введите email участника.',
            emailInvalid: 'Укажите корректный email длиной не более 254 символов.',
            emailDuplicate: 'Этот email уже указан в другой строке. Укажите другой адрес.',
            add: 'Добавить участника',
            remove: 'Удалить участника {number}',
            limit: 'В одной заявке может быть не больше 5 участников.',
            minimum: 'В заявке должен остаться хотя бы один участник.',
            submit: 'Отправить заявку',
            submitting: 'Отправляем заявку…',
            storageUnavailable:
                'Не удалось сохранить операцию в этой вкладке. Без сохранения восстановление после потери ответа не гарантируется.',
            continueWithoutRecovery: 'Продолжить без восстановления',
            recoveryPending:
                'В этой вкладке есть незавершённая заявка. Восстановите её явно, чтобы повторить исходную отправку.',
            recoverOperation: 'Восстановить исходную заявку',
            recoveryOriginal:
                'Показаны исходные данные незавершённой заявки. Повтор использует только этот снимок и прежний ключ.',
            recoveryChanged:
                'Данные изменены. Верните исходные значения, чтобы повторить именно эту операцию.',
            recoveryRestore: 'Вернуть исходные значения',
            recoveryOtherEvent:
                'В этой вкладке сохранена заявка для другого мероприятия. Вернитесь к нему, чтобы восстановить операцию.',
            recoveryAccepted:
                'Эта заявка уже принята. Создание повторно не выполняется; сохранён только идентификатор заявки.',
            startNewRegistration: 'Начать новую заявку',
            currentStateTitle: 'Текущее состояние заявки',
            readingCurrentState: 'Уточняем состояние заявки…',
            currentStateUnavailable:
                'Не удалось прочитать текущее состояние заявки. Повторите обновление.',
            refreshCurrentState: 'Обновить состояние',
            openApplication: 'Открыть заявку в кабинете',
            reservationExpired: 'Срок брони истёк',
            cancelled: 'Отменено',
            acceptedStorageUnavailable:
                'Идентификатор получен, но сохранить результат в этой вкладке не удалось. Он остаётся доступен только на этой странице.',
            submissionUnavailable:
                'Не удалось получить подтверждение заявки. Данные и ключ сохранены для повтора.',
            ownerChanged:
                'Сессия участника изменилась в другой вкладке. Заявка остановлена, а сохранённые данные удалены. Войдите снова перед началом новой заявки.',
            submissionRejected: 'Сервер не принял заявку. Проверьте данные и повторите попытку.',
            invalidRequest:
                'Сервер не принял данные заявки. Проверьте список участников и исправьте его.',
            duplicateParticipant:
                'В заявке повторяется email. Исправьте повторяющиеся строки и отправьте заявку снова.',
            alreadyRegistered: 'Некоторые указанные email уже занимают места на этом мероприятии.',
            alreadyRegisteredField: 'Этот email уже занимает место на мероприятии.',
            noSeats: 'Заявка отклонена целиком: свободно мест: {available}. Частичной записи нет.',
            noSeatsGeneric: 'Заявка отклонена целиком: свободных мест недостаточно.',
            representativeLimit:
                'Лимит представителя: {limit} мест. Для новой заявки доступно только {remaining}.',
            representativeLimitGeneric: 'Заявка превышает суммарный лимит мест представителя.',
            registrationNotOpen: 'Запись ещё не открыта. Открытие: {time}.',
            registrationNotOpenGeneric: 'Запись ещё не открыта.',
            registrationClosed: 'Запись на это мероприятие закрыта. Введённые данные сохранены.',
            capacityConflict:
                'Запись временно закрыта из-за конфликта вместимости. Введённые данные сохранены.',
            eventNotFound:
                'Мероприятие не найдено или больше недоступно. Введённые данные сохранены.',
            rateLimited: 'Слишком много заявок. Повторите отправку после задержки.',
            retryAfter: 'Повторите отправку через {seconds} сек.',
            retrySubmission: 'Повторить исходную заявку',
            requestReference: 'ID запроса',
            idempotencyConflict:
                'Ключ уже связан с другой заявкой. Новая заявка не отправлялась автоматически.',
            successTitle: 'Заявка принята',
            freeConfirmed: 'Места подтверждены сервером. Доставка письма может занять время.',
            paidPending: 'Заявка принята и ожидает оплаты. Ссылка на оплату появится позже.',
            replayNotice:
                'Получен неизменяемый результат повтора. Он не подтверждает текущее состояние платной брони.',
            groupId: 'ID заявки',
            seatId: 'ID места',
            seatStatus: 'Состояние места',
            pendingPayment: 'Ожидает оплаты',
            confirmed: 'Подтверждено',
        },
        metadata: {
            siteDescription: 'EventHub.',
            eventTitle: 'Мероприятие',
            eventDescription: 'Сведения о мероприятии EventHub.',
            catalogDescription: 'Каталог мероприятий EventHub.',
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
            invalidDates: 'Дата окончания должна быть не раньше даты начала.',
            shareSelection: 'Поделиться подборкой',
            linkCopied: 'Ссылка на подборку скопирована',
            shareError: 'Не удалось скопировать ссылку. Скопируйте её из адресной строки.',
            search: 'Поиск',
            city: 'Город',
            allCities: 'Все города',
            allTopics: 'Все темы',
            topic: 'Тема',
            filters: 'Фильтры',
            dates: 'Даты',
            from: 'С даты',
            to: 'По дату',
            availableOnly: 'Только со свободными местами',
            apply: 'Найти',
            previous: 'Назад',
            next: 'Далее',
        },
        shell: {
            catalog: 'Афиша',
            myEvents: 'Мои события',
            myEventsStub: 'Личный кабинет появится на следующем этапе',
            navigation: 'Основная навигация',
            menu: 'Меню',
            language: 'Язык интерфейса',
            openCabinet: 'Открыть личный кабинет',
            accountMenu: 'Меню аккаунта',
            signIn: 'Войти',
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
            catalog: 'Афиша',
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
            registered: 'Вы записаны',
            openOwnBooking: 'Открыть своё место в личном кабинете',
            reserved: 'Место забронировано',
            checking: 'Проверяем вашу запись…',
            readFailed: 'Не удалось проверить вашу запись.',
            retry: 'Повторить проверку',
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
        paymentResult: {
            title: 'Registration result',
            open: 'Open registration result',
            loading: 'Loading the current registration status…',
            failed: 'Could not read the registration result. Please refresh.',
            unavailable: 'Registration unavailable.',
            refresh: 'Refresh result',
            openCheckout: 'Open registration checkout',
            paymentId: 'Payment attempt ID',
            paymentMissing: 'There are no payment attempts yet.',
            paymentCreated: 'The payment attempt is being created.',
            paymentUncertain: 'The payment attempt result is not yet known.',
            paymentPending: 'The attempt is awaiting payment.',
            paymentSucceeded: 'The server confirmed the charge.',
            paymentFailed: 'The payment attempt was declined.',
            paymentExpired: 'The payment attempt has expired.',
            paymentApplying:
                'The payment result is still being applied. Each seat status is shown separately.',
            paymentAccounted: 'The server has accounted for the payment.',
            expiredHint:
                'The server reported that the reservation expired. The result may change after payment processing. Refresh to see the current status.',
            refundPending: 'A refund is in progress. The server has not confirmed completion yet.',
            refundPendingTotal: 'Refunds in progress for this payment attempt',
            refundCompletedTotal: 'Completed refunds for this payment attempt',
            refundCompleted: 'The server confirmed that the refund is completed.',
            refundOperations: 'Seat share refund operations',
            refundId: 'Refund ID',
            refundReasons: {
                cancelled_share: 'Refund of a cancelled seat share',
                late_capture_unrestored: 'Refund for seats not restored after a late payment',
                capture_after_start: 'Refund of a charge made at or after the event start',
                excess_payment: 'Refund of an excess payment',
            },
            emailHint:
                'Email delivery may take time. Seat status comes from the server and does not depend on receiving an email.',
        },
        checkout: {
            title: 'Registration checkout',
            participants: 'Remaining participants',
            seatPrice: 'Saved seat price',
            total: 'Registration total',
            currency: 'Currency',
            snapshotHint:
                'Prices were saved at registration and do not depend on the current event price.',
            empty: 'There are no remaining participants in this registration.',
            cancelled: 'All seats in this registration have been cancelled.',
            loading: 'Loading registration participants and total…',
            failed: 'Could not load current registration data. Please retry.',
            unavailable: 'Registration unavailable.',
            retry: 'Retry loading',
            deadline: 'Reservation deadline',
            remaining: 'Time remaining',
            deadlineReached:
                'The reservation time has elapsed on this device. The server determines the registration and payment outcome.',
            continuePayment: 'Continue payment',
            pay: 'Pay for the whole registration',
            retryPayment: 'Start a new payment attempt',
            recoverPayment: 'Recover payment attempt',
            paymentLoading: 'Checking the registration and requesting a group payment…',
            paymentUnknown:
                'The payment attempt outcome is unknown. Recover the original operation with the same key.',
            paymentRejected:
                'The gateway definitively rejected this attempt. If the server allows payment, you can explicitly start another attempt within the original reservation.',
            paymentWaiting:
                'The server is processing the payment outcome. Refresh the registration data.',
            paymentUnavailable:
                'Payment cannot be continued now. Check the current registration data.',
            paymentConflict:
                'This payment key belongs to another operation. No new attempt is created automatically.',
        },
        cabinet: {
            title: 'My events',
            eyebrow: 'Personal account',
            viewDetails: 'Registration details',
            openEvent: 'Open event',
            intro: 'Your seats and the registrations you created are available here.',
            registration: 'Participant seat',
            group: 'Group registration',
            wholeGroup: 'Whole registration',
            actions: {
                title: 'Available actions',
                payerOnly: 'Only the registration author can continue the group payment.',
                payReasons: {
                    free: 'No payment is required for this registration.',
                    hold_expired: 'The reservation has expired. Payment cannot be continued.',
                    no_pending_seats: 'No seats in this registration are awaiting payment.',
                    payment_already_accounted:
                        'Payment for this registration has already been accounted for.',
                    awaiting_reconciliation:
                        'The previous payment is still being reconciled. Wait for reconciliation before continuing payment.',
                    unavailable: 'Payment cannot be continued right now. Refresh the data.',
                },
                cancelReasons: {
                    cancelled: 'This seat has already been cancelled.',
                    expired: 'The seat reservation has expired. Cancellation is unavailable.',
                    cancellation_closed: 'The cancellation deadline has passed.',
                    unavailable: 'Cancellation is unavailable right now. Refresh the data.',
                },
            },
            reschedule: {
                title: 'Event rescheduled',
                previous: 'Previous start',
                next: 'New start after rescheduling',
                conditions:
                    'The current event date determines the deadlines for a new cancellation. The server checks the final conditions.',
            },
            cancellationPreview: {
                open: 'Cancel seat',
                title: 'Cancel participant seat',
                description:
                    'Review the selected seat and the cancellation consequences before confirming.',
                loading: 'Checking the seat and cancellation terms…',
                ready: 'Cancellation terms loaded. Review the consequences before confirming.',
                failed: 'Could not check the cancellation terms. Try loading them again.',
                missing:
                    'The server did not provide a refund forecast. Confirmation is unavailable.',
                cutoff: 'Cancellation available until',
                release:
                    'Once cancellation is accepted, only this seat will be released. The other seats in the registration will remain.',
                forecast: 'Server refund forecast',
                outcomes: {
                    not_required:
                        'No refund is required: no payment has been accounted for this seat.',
                    full_refund:
                        'A full refund of the paid share for this seat is forecast. The transfer may take time.',
                    no_refund: 'The seat will be cancelled without a refund.',
                    awaiting_reconciliation:
                        'Payment is still being reconciled. Cancellation will release the seat, but any charge and the final refund amount are still unknown.',
                },
                payer: 'Any refund goes to the registration payer and covers only the selected seat’s share.',
                provisional:
                    'This forecast reflects the time of this reading. The server will check the terms again when cancellation is submitted; they may change.',
                acknowledge:
                    'I understand whose seat will be released and have reviewed the refund forecast.',
                confirm: 'Confirm seat cancellation',
                keep: 'Keep seat and close',
            },
            cancellationResult: {
                announcement: 'Seat cancellation status',
                open: 'Cancellation result',
                description:
                    'Cancellation status and seat details. Retrying an unknown outcome requires a separate action.',
                close: 'Close',
                submitting: 'Submitting seat cancellation…',
                accepted: 'The server accepted the cancellation: the seat is cancelled.',
                rejected: 'The server rejected the seat cancellation.',
                unknown:
                    'The cancellation outcome is unknown. Refresh the seat details or explicitly retry the original cancellation with the same key. There is no automatic retry.',
                storageUnavailable:
                    'Recovery after reload is unavailable because tab storage is not working. The original cancellation can only be retried in this open view.',
                keyConflict:
                    'This operation key was already used for a different command. A new key will not be generated automatically. Refresh the seat details.',
                rateLimited:
                    'The server has limited request frequency. Retrying the original cancellation requires your action.',
                retryAfter: 'Retry available after:',
                retryOperation: 'Retry original cancellation',
                requestId: 'Request ID',
                financial: 'Financial result',
                outcomes: {
                    not_required: 'No refund is required according to the server.',
                    awaiting_reconciliation:
                        'The seat is cancelled. Payment is still being reconciled and the final refund amount is unknown.',
                    no_refund: 'The seat is cancelled without a refund.',
                    refund_pending:
                        'The paid share for this seat is being refunded. The transfer may take time.',
                    refunded: 'The paid share for this seat has been refunded.',
                    refund_failed: 'The refund failed. The seat remains cancelled.',
                },
                refundStatuses: {
                    reserved: 'Refund scheduled',
                    uncertain: 'Refund outcome is being checked',
                    succeeded: 'Refund completed',
                    failed: 'Refund failed',
                },
                refreshing: 'Refreshing seat details…',
                refreshFailed:
                    'Could not refresh the seat details. Retry the read to check its state.',
            },
            cancellationSnapshot: {
                title: 'Saved cancellation',
                cancelledAt: 'Cancellation accepted',
                eventStart: 'Event start at cancellation',
                window: 'Time before the start at cancellation',
                windows: {
                    at_or_before_24h: 'At least 24 hours',
                    less_than_24h: 'Less than 24 hours',
                },
                explanation:
                    'Rescheduling does not change the basis of the earlier cancellation or promise a new refund. The current financial result is shown separately.',
            },
            eventDetails: {
                title: 'Event',
                startsAt: 'Starts',
                endsAt: 'Ends',
                timezone: 'Event time zone',
                unpublishedText:
                    'Unpublishing does not change the seat, payment or refund status. Access to full details is checked when you open the event.',
            },
            groupDetails: {
                total: 'Remaining seats total',
                participants: 'Registration participants',
                refresh: 'Refresh registration data',
                refreshing: 'Refreshing registration data…',
                updated: 'Registration data updated.',
            },
            unavailable: 'Registration unavailable',
            failed: 'Could not load registrations. Please try again later.',
            refreshFailed:
                'Could not refresh registrations. The last loaded data is shown and may be out of date.',
            retryRead: 'Retry loading',
            refreshing: 'Refreshing list…',
            navigation: 'Account navigation',
            back: 'Back to my events',
            loading: 'Loading your events…',
            emptyCurrentTitle: 'You have no upcoming events yet',
            emptyPastTitle: 'You have no past events yet',
            emptyCurrentDescription:
                'Upcoming events booked with your verified email and seats you booked for others will appear here.',
            emptyPastDescription:
                'Past events booked with your verified email and seats you booked for others will appear here.',
            viewPast: 'Past events',
            viewCurrent: 'Upcoming events',
            emptyPage:
                'There are no registrations on this page. This period has events on other pages.',
            firstPage: 'Go to the first page',
            periodNavigation: 'Event periods',
            pagination: 'Event pages',
            previousPage: 'Previous page',
            nextPage: 'Next page',
            pagePosition: 'Page {page} of {pages}',
            place: {
                participant: 'Participant',
                price: 'Seat price at registration',
                refund: 'Refund',
                refresh: 'Refresh seat details',
                refreshing: 'Refreshing seat details…',
                updated: 'Seat details updated.',
                paymentNotRequired: 'Payment is not required',
                paymentUnknown:
                    'No payment information. This does not confirm that no charge occurred.',
                paymentFailed: 'Payment attempt failed',
                paymentExpired: 'Payment attempt expired',
                paymentShare: 'Payment amounts cover only this seat.',
                reconciliation: 'Checking the payment result. The outcome is not yet known.',
                refundUnknown:
                    'No refund information. The outcome may change after payment reconciliation.',
                refundNotRequired: 'Refund is not required',
                refundFailed: 'Refund failed',
                refundPayer: 'The refund covers only this seat and goes to the registration payer.',
            },
        },
        auth: {
            eyebrow: 'Passwordless sign in',
            title: 'All your events in one place',
            intro: 'Use the email from your registration. No account is needed in advance.',
            email: 'Email address',
            emailRequired: 'Enter your email address.',
            emailInvalid: 'Enter a valid email address with no more than 254 characters.',
            sendCode: 'Get a code',
            codeRequestForbidden: 'The server rejected the request. No new code was sent.',
            submitting: 'Requesting a code…',
            rateLimited: 'Too many requests. Try sending again later.',
            retryAfter: 'Wait at least {seconds} seconds before requesting again.',
            networkError:
                'We could not get a server response. The request may have been accepted. If you already received a code, continue to the code step or explicitly request another code.',
            continueWithCode: 'I already have a code',
            codeTitle: 'Enter your email code',
            accepted:
                'Your code request was accepted for processing. Email delivery may take time.',
            codeHint: 'Continue with the six-digit code for this email address.',
            notAuthenticated: 'You will be signed in only after the code is verified.',
            code: 'Six-digit code',
            codeRequired: 'Enter the six-digit code.',
            codeInvalid: 'The code must contain exactly six digits.',
            verifyCode: 'Sign in',
            verifying: 'Verifying code…',
            verificationError:
                'The code is incorrect or no longer valid. Check the latest code you received or request a new one.',
            verificationUnavailable:
                'We could not confirm sign in. Check your connection and try again or request a new code.',
            resendCode: 'Request a new code',
            resending: 'Requesting a new code…',
            changeEmail: 'Change email',
            signedInTitle: 'You are signed in',
            signedIn: 'The server has verified your email. You can continue.',
            checkingSession: 'Checking your session…',
            sessionChanged: 'Your session changed. Refresh the page for the current account.',
            refreshSession: 'Refresh page',
            sessionExpired:
                'Sign in again to continue. Pending actions have not been submitted automatically.',
            sessionUnavailable:
                'We could not verify your session. Protected actions are unavailable. Try signing in again.',
            signOut: 'Sign out',
            signedOut: 'You are signed out. Sign in again to continue.',
            revokeUnconfirmed:
                'Access in this tab is closed and saved data has been removed. We could not confirm session revocation on the server. Sign in again to continue.',
            continue: 'Continue',
            privacy:
                'Email verification only grants access to linked registrations. Representatives also see colleagues’ registrations they created.',
        },
        registration: {
            title: 'Event registration',
            backToEvent: 'Back to event',
            mode: 'Who is attending',
            self: 'For myself',
            group: 'For colleagues or a group',
            groupHint:
                'Enter 1 to 5 participants. You do not have to take a seat yourself. Colleagues do not need accounts in advance.',
            selfHint: 'For an individual registration, enter one participant’s name and email.',
            selfUnavailable: 'Keep one participant to select “For myself”.',
            participant: 'Participant {number}',
            count: 'Participants: {count} of 5',
            name: 'Name',
            email: 'Email',
            nameRequired: 'Enter the participant’s name.',
            nameInvalid: 'Enter a name with no more than 200 characters and no null bytes.',
            emailRequired: 'Enter the participant’s email.',
            emailInvalid: 'Enter a valid email address with no more than 254 characters.',
            emailDuplicate: 'This email is already used in another row. Enter a different address.',
            add: 'Add participant',
            remove: 'Remove participant {number}',
            limit: 'A registration can include at most 5 participants.',
            minimum: 'Keep at least one participant in the registration.',
            submit: 'Send registration',
            submitting: 'Sending registration…',
            storageUnavailable:
                'This tab could not save the operation. Recovery after a lost response is not guaranteed without that saved context.',
            continueWithoutRecovery: 'Continue without recovery',
            recoveryPending:
                'This tab has an unfinished registration. Recover it explicitly before retrying the original request.',
            recoverOperation: 'Recover the original registration',
            recoveryOriginal:
                'The original data is shown. A replay uses only this snapshot and the previous key.',
            recoveryChanged:
                'The visible data changed. Restore the original values before replaying this operation.',
            recoveryRestore: 'Restore original values',
            recoveryOtherEvent:
                'This tab has a saved registration for another event. Return to that event to recover it.',
            recoveryAccepted:
                'This registration was already accepted. Creation will not be repeated; only its registration ID is kept.',
            startNewRegistration: 'Start a new registration',
            currentStateTitle: 'Current registration state',
            readingCurrentState: 'Checking the current registration state…',
            currentStateUnavailable:
                'Could not read the current registration state. Try refreshing it.',
            refreshCurrentState: 'Refresh state',
            openApplication: 'Open the registration in your account',
            reservationExpired: 'Reservation expired',
            cancelled: 'Cancelled',
            acceptedStorageUnavailable:
                'The ID was received, but this tab could not save the accepted result. It remains available only on this page.',
            submissionUnavailable:
                'We could not confirm the registration. The original data and key are kept for retry.',
            ownerChanged:
                'The participant session changed in another tab. This registration was stopped and its saved data was removed. Sign in again before starting a new registration.',
            submissionRejected:
                'The server did not accept the registration. Check the data and try again.',
            invalidRequest:
                'The server rejected the registration data. Check the participant list and correct it.',
            duplicateParticipant:
                'The same email appears more than once in this registration. Correct the duplicate rows and send again.',
            alreadyRegistered:
                'Some of the supplied email addresses already have seats at this event.',
            alreadyRegisteredField: 'This email already has a seat at the event.',
            noSeats:
                'The whole registration was rejected: {available} seats remain. No partial registration was created.',
            noSeatsGeneric:
                'The whole registration was rejected because there are not enough seats.',
            representativeLimit:
                'Representative limit: {limit} seats. Only {remaining} more seat is available for this registration.',
            representativeLimitGeneric:
                'This registration exceeds the representative’s total seat limit.',
            registrationNotOpen: 'Registration is not open yet. It opens at {time}.',
            registrationNotOpenGeneric: 'Registration is not open yet.',
            registrationClosed:
                'Registration for this event is closed. Your entered data was kept.',
            capacityConflict:
                'Registration is temporarily closed because event capacity is inconsistent. Your entered data was kept.',
            eventNotFound:
                'The event was not found or is no longer available. Your entered data was kept.',
            rateLimited: 'Too many registration requests. Wait before trying again.',
            retryAfter: 'Try again in {seconds} seconds.',
            retrySubmission: 'Retry the original registration',
            requestReference: 'Request ID',
            idempotencyConflict:
                'This key is already tied to another request. A new registration was not sent automatically.',
            successTitle: 'Registration accepted',
            freeConfirmed: 'The server confirmed the seats. Email delivery may take time.',
            paidPending:
                'The registration was accepted and is awaiting payment. A payment link will be available later.',
            replayNotice:
                'This is the immutable result of a replay. It does not confirm the current state of a paid reservation.',
            groupId: 'Registration ID',
            seatId: 'Seat ID',
            seatStatus: 'Seat status',
            pendingPayment: 'Awaiting payment',
            confirmed: 'Confirmed',
        },
        metadata: {
            siteDescription: 'EventHub.',
            eventTitle: 'Event',
            eventDescription: 'Event details on EventHub.',
            catalogDescription: 'Browse events on EventHub.',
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
            invalidDates: 'The end date must not be earlier than the start date.',
            shareSelection: 'Share selection',
            linkCopied: 'Selection link copied',
            shareError: 'Could not copy the link. Copy it from the address bar.',
            search: 'Search',
            city: 'City',
            allCities: 'All cities',
            allTopics: 'All topics',
            topic: 'Topic',
            filters: 'Filters',
            dates: 'Dates',
            from: 'From date',
            to: 'To date',
            availableOnly: 'Only events with free seats',
            apply: 'Find events',
            previous: 'Previous',
            next: 'Next',
        },
        shell: {
            catalog: 'Events',
            myEvents: 'My events',
            myEventsStub: 'The participant cabinet arrives in a later milestone',
            navigation: 'Main navigation',
            menu: 'Menu',
            language: 'Interface language',
            openCabinet: 'Open your account',
            accountMenu: 'Account menu',
            signIn: 'Sign in',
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
            catalog: 'Events',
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
            registered: 'You are registered',
            openOwnBooking: 'Open your seat in your account',
            reserved: 'Your seat is reserved',
            checking: 'Checking your registration…',
            readFailed: 'Could not check your registration.',
            retry: 'Check again',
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

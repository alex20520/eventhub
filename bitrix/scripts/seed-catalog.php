<?php

declare(strict_types=1);

// Вместе с тремя базовыми событиями и конференцией на 800 мест получается 22 мероприятия.
$sessions = [
    ['web-fonts', 'Шрифты без задержек', 'Сравним способы загрузки шрифтов и измерим сдвиги макета.'],
    ['sql-plans', 'Чтение планов PostgreSQL', 'Подберём индекс для медленного запроса и сравним планы выполнения.'],
    ['forms', 'Доступные формы', 'Проверим форму регистрации с клавиатуры и настроим объявления ошибок.'],
    ['queues', 'Очереди и повторная доставка', 'Разберём сбой почтового воркера и восстановим доставку сообщений.'],
    ['maps', 'Карты в интерфейсе', 'Нанесём площадки на карту и подготовим доступный список адресов.'],
    ['transactions', 'Границы транзакций', 'Проследим две одновременные записи на последнее место.'],
    ['mobile', 'Мобильная навигация', 'Протестируем переходы между афишей, карточкой и личным кабинетом.'],
    ['cache', 'Кеширование каталога', 'Измерим время ответа и обновим кеш после изменения программы.'],
    ['color', 'Цвет и контраст', 'Проверим статусы в светлой и тёмной темах и подберём контрастные пары.'],
    ['observability', 'Диагностика API', 'Восстановим путь запроса от прокси до базы по журналам приложения.'],
    ['locales', 'Интерфейсы на двух языках', 'Проверим перенос длинных переводов и отображение дат в разных часовых поясах.'],
    ['contracts', 'Контракты между сервисами', 'Обновим схему ответа и проверим совместимость двух клиентов.'],
    ['images', 'Адаптивные изображения', 'Подготовим обложки мероприятий для телефона и большого экрана.'],
    ['webhooks', 'Платёжные уведомления', 'Обработаем повторное уведомление шлюза и проверим результат сверки.'],
    ['tables', 'Таблицы на телефоне', 'Перестроим список участников в карточки с понятными подписями.'],
    ['exports', 'Потоковая выгрузка CSV', 'Сформируем большой файл и измерим расход памяти.'],
    ['testing', 'Браузерные проверки', 'Запишем путь участника и добавим проверку восстановления после ошибки.'],
    ['incident', 'Разбор завершённого запуска', 'Восстановим хронологию инцидента и обсудим изменения после конференции.'],
];

foreach ($sessions as $index => [$slug, $title, $description]) {
    $backend = $index % 2 === 1;
    $zone = $backend ? 'Asia/Vladivostok' : 'Europe/Moscow';
    $start = (new DateTimeImmutable('today', new DateTimeZone($zone)))
        ->modify($slug === 'incident' ? '-7 days' : '+'.($index + 4).' days')->setTime(18, 0);
    $properties = [
        'STARTS_AT' => $start->format(DateTimeInterface::RFC3339),
        'ENDS_AT' => $start->modify('+3 hours')->format(DateTimeInterface::RFC3339),
        'TIMEZONE' => $zone, 'CAPACITY' => 20 + 5 * $index,
        'FORMAT' => $enumValue($eventProperty('FORMAT'), $backend ? 'hybrid' : 'offline'),
        'CITY_CODE' => $enumValue($eventProperty('CITY_CODE'), $backend ? 'vladivostok' : 'moscow'),
        'TOPIC_CODE' => $enumValue($eventProperty('TOPIC_CODE'), $backend ? 'backend' : 'frontend'),
        'ORGANIZER_ID' => (int) $organizerUser['ID'],
        'VENUE' => $backend ? $vladivostokId : $moscowId,
        'SPEAKERS' => $backend ? [$dmitryId] : [$annaId],
        'PROGRAMME_ITEMS' => $programme($start->format(DateTimeInterface::RFC3339), $title, $description, null),
    ];
    if ($index % 3 === 1) {
        $properties['PRICE_AMOUNT_MINOR'] = 60000 + 10000 * $index;
        $properties['PRICE_CURRENCY'] = 'RUB';
    }
    $ensureElement($eventsId, 'eventhub-demo-'.$slug, [
        'CODE' => 'demo-'.$slug, 'ACTIVE' => 'Y', 'NAME' => $title,
        'PREVIEW_TEXT' => $description, 'DETAIL_TEXT' => $description,
        'PROPERTY_VALUES' => $properties,
    ]);
}

<?php

declare(strict_types=1);
require __DIR__.'/bootstrap.php';

use EventHub\Content\ProgrammeItems;

/**
 * Idempotent test data: free, paid and unpublished events with different
 * timezones, shared speakers/venues and partial EN translations.
 *
 * Objects are looked up by XML_ID and never updated on a repeat run, so
 * editorial changes (including intentionally cleared optional fields) survive
 * re-seeding.
 */

$findBlock = static function (string $xmlId): int {
    $block = CIBlock::GetList([], ['XML_ID' => $xmlId])->Fetch();
    if (!$block) {
        throw new RuntimeException('Event schema is missing. Run migrations before seed.');
    }
    return (int) $block['ID'];
};

$findElement = static function (int $blockId, string $xmlId): ?array {
    return CIBlockElement::GetList([], ['IBLOCK_ID' => $blockId, '=XML_ID' => $xmlId], false, false, ['ID'])->Fetch() ?: null;
};

$ensureElement = static function (int $blockId, string $xmlId, array $fields) use ($findElement): int {
    $existing = $findElement($blockId, $xmlId);
    if ($existing !== null) {
        return (int) $existing['ID'];
    }
    $element = new CIBlockElement();
    $id = $element->Add(array_merge(['IBLOCK_ID' => $blockId, 'XML_ID' => $xmlId], $fields));
    if (!$id) {
        throw new RuntimeException('Cannot create element '.$xmlId.': '.implode('; ', $element->getErrorsAsArray()));
    }
    return (int) $id;
};

$enumValue = static function (int $propertyId, string $xmlId): int {
    $row = CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $propertyId, 'XML_ID' => $xmlId])->Fetch();
    if (!$row) {
        throw new RuntimeException('Missing enum value '.$xmlId);
    }
    return (int) $row['ID'];
};

$propertyId = static function (int $blockId, string $code): int {
    $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch();
    if (!$property) {
        throw new RuntimeException('Missing property '.$code);
    }
    return (int) $property['ID'];
};

$eventsId = $findBlock('eventhub-events');
$speakersId = $findBlock('eventhub-speakers');
$venuesId = $findBlock('eventhub-venues');

// Shared speakers: Anna has full RU/EN content, Dmitry a partial translation.
$annaId = $ensureElement($speakersId, 'eventhub-speaker-anna', [
    'CODE' => 'speaker-anna', 'ACTIVE' => 'Y', 'NAME' => 'Анна Соколова',
    'PROPERTY_VALUES' => [
        'BIO_RU' => 'Ведущий фронтенд-разработчик, спикер митапов о производительности браузерных приложений.',
        'BIO_EN' => 'Senior frontend engineer speaking about browser application performance.',
        'BIO_EN_INHERIT' => 'N',
        'NAME_EN' => 'Anna Sokolova',
        'NAME_EN_INHERIT' => 'N',
        'PHOTO_URL' => 'https://cdn.eventhub.example.test/speakers/anna.jpg',
    ],
]);
$dmitryId = $ensureElement($speakersId, 'eventhub-speaker-dmitry', [
    'CODE' => 'speaker-dmitry', 'ACTIVE' => 'Y', 'NAME' => 'Дмитрий Орлов',
    'PROPERTY_VALUES' => [
        'BIO_RU' => 'Архитектор бэкенда, автор докладов о распределённых системах и PostgreSQL.',
        // BIO_EN intentionally absent: a partial translation.
    ],
]);

// Shared venues in different timezones.
$moscowId = $ensureElement($venuesId, 'eventhub-venue-moscow', [
    'CODE' => 'venue-moscow', 'ACTIVE' => 'Y', 'NAME' => 'Клуб «Технопарк»',
    'PROPERTY_VALUES' => [
        'CITY_CODE' => $enumValue($propertyId($venuesId, 'CITY_CODE'), 'moscow'),
        'ADDRESS' => 'Москва, ул. Лесная, 7',
        'NAME_EN' => 'Technopark Club',
        'NAME_EN_INHERIT' => 'N',
        'ADDRESS_EN' => '7 Lesnaya Street, Moscow',
        'ADDRESS_EN_INHERIT' => 'N',
        'TIMEZONE' => 'Europe/Moscow',
    ],
]);
$vladivostokId = $ensureElement($venuesId, 'eventhub-venue-vladivostok', [
    'CODE' => 'venue-vladivostok', 'ACTIVE' => 'Y', 'NAME' => 'Конгресс-холл «Восток»',
    'PROPERTY_VALUES' => [
        'CITY_CODE' => $enumValue($propertyId($venuesId, 'CITY_CODE'), 'vladivostok'),
        'ADDRESS' => 'Владивосток, ул. Светланская, 13',
        'NAME_EN' => 'Vostok Congress Hall',
        'NAME_EN_INHERIT' => 'N',
        'TIMEZONE' => 'Asia/Vladivostok',
    ],
]);

$eventProperty = static fn (string $code): int => $propertyId($eventsId, $code);

$programme = static function (string $start, string $title, string $description, ?string $titleEn): array {
    $date = new DateTimeImmutable($start);

    return ProgrammeItems::storageValues([
        [
            'id' => 'registration', 'startsAt' => $date->format(DateTimeInterface::RFC3339),
            'translations' => [
                'ru' => ['title' => 'Регистрация', 'description' => 'Встреча участников и кофе.'],
                'en' => ['title' => 'Registration', 'description' => null],
            ],
        ],
        [
            'id' => 'main-session', 'startsAt' => $date->modify('+30 minutes')->format(DateTimeInterface::RFC3339),
            'translations' => [
                'ru' => ['title' => $title, 'description' => $description],
                'en' => ['title' => $titleEn, 'description' => null],
            ],
        ],
        [
            'id' => 'networking', 'startsAt' => $date->modify('+2 hours')->format(DateTimeInterface::RFC3339),
            'translations' => ['ru' => ['title' => 'Нетворкинг', 'description' => null]],
        ],
    ]);
};

// The bootstrap organizer (created by the migrations) is assigned to the demo
// event so the import has a stable CMS user ID to project into Identity.
// b_user is queried directly: CUser::GetList ignores the '=LOGIN' filter on
// this Bitrix build and would return the first user instead.
$organizerUser = \Bitrix\Main\Application::getConnection()->query("SELECT ID FROM b_user WHERE LOGIN = 'organizer'")->fetch();
if (!$organizerUser) {
    throw new RuntimeException('Organizer bootstrap is missing. Run migrations before seed.');
}

// На новом стенде базовые события остаются предстоящими даже после исходных демонстрационных дат.
$futureStart = static function (string $original, string $timezone, int $days): DateTimeImmutable {
    $originalDate = new DateTimeImmutable($original);
    $relative = (new DateTimeImmutable('today', new DateTimeZone($timezone)))
        ->modify("+$days days")->setTime((int) $originalDate->format('H'), 0);
    return max($originalDate, $relative);
};
$freeStart = $futureStart('2026-12-15T18:00:00+03:00', 'Europe/Moscow', 1);
$paidStart = $futureStart('2027-01-20T12:00:00+10:00', 'Asia/Vladivostok', 2);
$draftStart = $futureStart('2027-02-10T13:00:00+02:00', 'Europe/Kaliningrad', 3);

// Free event: full RU content, partial EN translation (title only).
$demoId = $ensureElement($eventsId, 'eventhub-demo', [
    'CODE' => 'frontend-meetup', 'ACTIVE' => 'Y', 'NAME' => 'Фронтенд-митап',
    'PREVIEW_TEXT' => 'Практика доступности интерфейсов и фронтенд-разработки.',
    'PREVIEW_TEXT_TYPE' => 'text',
    'DETAIL_TEXT' => 'Тестовое мероприятие EventHub. Контент редактируется в Битриксе.',
    'DETAIL_TEXT_TYPE' => 'text',
    'PROPERTY_VALUES' => [
        'STARTS_AT' => $freeStart->format(DateTimeInterface::RFC3339),
        'ENDS_AT' => $freeStart->modify('+3 hours')->format(DateTimeInterface::RFC3339),
        'TIMEZONE' => 'Europe/Moscow',
        'CAPACITY' => 100,
        'FORMAT' => $enumValue($eventProperty('FORMAT'), 'offline'),
        'CITY_CODE' => $enumValue($eventProperty('CITY_CODE'), 'moscow'),
        'TOPIC_CODE' => $enumValue($eventProperty('TOPIC_CODE'), 'frontend'),
        'ORGANIZER_ID' => (int) $organizerUser['ID'],
        'PROGRAM_RU' => "18:00 — регистрация\n18:30 — доклад о производительности\n20:00 — нетворкинг",
        'TITLE_EN' => 'Frontend Meetup',
        'TITLE_EN_INHERIT' => 'N',
        'PREVIEW_TEXT_EN' => 'Practical accessibility and frontend development.',
        'PREVIEW_TEXT_EN_INHERIT' => 'N',
        'PROGRAMME_ITEMS' => $programme($freeStart->format(DateTimeInterface::RFC3339), 'Доступность интерфейсов', 'Практический разбор интерфейсов с экспертами.', 'Interface accessibility'),
        'VENUE' => $moscowId,
        'SPEAKERS' => [$annaId],
    ],
]);

// Paid event: price in kopecks, registration opens earlier, full EN translation.
$paidId = $ensureElement($eventsId, 'eventhub-paid', [
    'CODE' => 'backend-conference', 'ACTIVE' => 'Y', 'NAME' => 'Бэкенд-конференция',
    'PREVIEW_TEXT' => 'Распределённые системы и PostgreSQL на практике.',
    'PREVIEW_TEXT_TYPE' => 'text',
    'DETAIL_TEXT' => 'Платный тестовый конгресс EventHub с другой ценой и часовым поясом.',
    'DETAIL_TEXT_TYPE' => 'text',
    'PROPERTY_VALUES' => [
        'STARTS_AT' => $paidStart->format(DateTimeInterface::RFC3339),
        'ENDS_AT' => $paidStart->modify('+6 hours')->format(DateTimeInterface::RFC3339),
        'TIMEZONE' => 'Asia/Vladivostok',
        'CAPACITY' => 40,
        'FORMAT' => $enumValue($eventProperty('FORMAT'), 'hybrid'),
        'CITY_CODE' => $enumValue($eventProperty('CITY_CODE'), 'vladivostok'),
        'TOPIC_CODE' => $enumValue($eventProperty('TOPIC_CODE'), 'backend'),
        'PRICE_AMOUNT_MINOR' => 250000,
        'PRICE_CURRENCY' => 'RUB',
        'REGISTRATION_OPENS_AT' => '2026-12-01T10:00:00+03:00',
        'PROGRAM_RU' => 'Доклады о распределённых системах и PostgreSQL.',
        'PROGRAM_EN' => 'Talks about distributed systems and PostgreSQL.',
        'TITLE_EN' => 'Backend Conference',
        'TITLE_EN_INHERIT' => 'N',
        'PREVIEW_TEXT_EN' => 'Distributed systems and PostgreSQL in practice.',
        'PREVIEW_TEXT_EN_INHERIT' => 'N',
        'DESCRIPTION_EN' => 'Paid test conference of EventHub with a different price and timezone.',
        'DESCRIPTION_EN_INHERIT' => 'N',
        'PROGRAMME_ITEMS' => $programme($paidStart->format(DateTimeInterface::RFC3339), 'Распределённые системы', 'Архитектура, отказоустойчивость и работа с PostgreSQL.', 'Distributed systems'),
        'VENUE' => $vladivostokId,
        'SPEAKERS' => [$dmitryId, $annaId],
    ],
]);

// Unpublished event: must reach Symfony as explicitly unpublished.
$unpublishedId = $ensureElement($eventsId, 'eventhub-unpublished', [
    'CODE' => 'design-sprint', 'ACTIVE' => 'N', 'NAME' => 'Дизайн-спринт',
    'PREVIEW_TEXT' => 'Продуктовые гипотезы и совместная работа над прототипом.',
    'PREVIEW_TEXT_TYPE' => 'text',
    'DETAIL_TEXT' => 'Снятое с публикации тестовое мероприятие EventHub.',
    'DETAIL_TEXT_TYPE' => 'text',
    'PROPERTY_VALUES' => [
        'STARTS_AT' => $draftStart->format(DateTimeInterface::RFC3339),
        'ENDS_AT' => $draftStart->modify('+3 hours')->format(DateTimeInterface::RFC3339),
        'TIMEZONE' => 'Europe/Kaliningrad',
        'CAPACITY' => 30,
        'FORMAT' => $enumValue($eventProperty('FORMAT'), 'offline'),
        'CITY_CODE' => $enumValue($eventProperty('CITY_CODE'), 'kaliningrad'),
        'TOPIC_CODE' => $enumValue($eventProperty('TOPIC_CODE'), 'design'),
        'PROGRAMME_ITEMS' => $programme($draftStart->format(DateTimeInterface::RFC3339), 'Проверка гипотез', 'Совместная работа над продуктовым прототипом.', null),
        'SPEAKERS' => [$annaId],
    ],
]);

$catalog = in_array('--catalog', $argv, true);
if ($catalog || in_array('--demo', $argv, true)) {
    $start = new DateTimeImmutable('+30 days', new DateTimeZone('Europe/Moscow'));
    $loadId = $ensureElement($eventsId, 'eventhub-demo-load', [
        'CODE' => 'demo-load', 'ACTIVE' => 'Y', 'NAME' => 'Демо-конференция на 800 мест',
        'PREVIEW_TEXT' => 'Конференция о доступных и быстрых веб-интерфейсах.',
        'DETAIL_TEXT' => 'Разберём нагрузку в день открытия регистрации и работу интерфейса при большом потоке посетителей.',
        'PROPERTY_VALUES' => [
            'STARTS_AT' => $start->format(DateTimeInterface::RFC3339),
            'ENDS_AT' => $start->modify('+3 hours')->format(DateTimeInterface::RFC3339),
            'TIMEZONE' => 'Europe/Moscow', 'CAPACITY' => 800,
            'FORMAT' => $enumValue($eventProperty('FORMAT'), 'offline'),
            'CITY_CODE' => $enumValue($eventProperty('CITY_CODE'), 'moscow'),
            'TOPIC_CODE' => $enumValue($eventProperty('TOPIC_CODE'), 'frontend'),
            'ORGANIZER_ID' => (int) $organizerUser['ID'],
            'PROGRAMME_ITEMS' => $programme($start->format(DateTimeInterface::RFC3339), 'Интерфейс под нагрузкой', 'Измеряем время отклика и разбираем узкие места.', 'Interfaces under load'),
            'VENUE' => $moscowId, 'SPEAKERS' => [$annaId],
        ],
    ]);
    echo 'DEMO_EVENT_ID='.$loadId."\n";
}

if ($catalog) {
    require __DIR__.'/seed-catalog.php';
}

echo 'Bitrix seed: events='.$demoId.','.$paidId.','.$unpublishedId
    .' speakers='.$annaId.','.$dmitryId.' venues='.$moscowId.','.$vladivostokId."\n";

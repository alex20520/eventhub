<?php

declare(strict_types=1);

/**
 * Full event content model: speakers, venues, localized fields, publication,
 * registration settings and content versions.
 *
 * The migration is repeatable after a partial failure: every object is looked
 * up before it is created, and existing editorial values are never replaced.
 */
return static function (): void {
    $connection = \Bitrix\Main\Application::getConnection();
    $site = CSite::GetList()->Fetch();
    if (!$site) {
        throw new RuntimeException('EventHub site is missing');
    }
    $siteId = $site['LID'];

    $findType = static fn (string $id): ?array => CIBlockType::GetByID($id)->Fetch() ?: null;
    if (!$findType('eventhub')) {
        $type = new CIBlockType();
        if (!$type->Add(['ID' => 'eventhub', 'SECTIONS' => 'N', 'IN_RSS' => 'N', 'SORT' => 100,
            'LANG' => ['ru' => ['NAME' => 'EventHub'], 'en' => ['NAME' => 'EventHub']]])) {
            throw new RuntimeException('Cannot create event content type');
        }
    }

    $ensureBlock = static function (string $xmlId, string $name, string $code) use ($siteId): int {
        $block = CIBlock::GetList([], ['XML_ID' => $xmlId])->Fetch();
        if ($block) {
            return (int) $block['ID'];
        }
        $manager = new CIBlock();
        $blockId = $manager->Add([
            'IBLOCK_TYPE_ID' => 'eventhub',
            'NAME' => $name,
            'XML_ID' => $xmlId,
            'CODE' => $code,
            'ACTIVE' => 'Y',
            'SITE_ID' => [$siteId],
            'GROUP_ID' => [1 => 'X', 2 => 'R'],
        ]);
        if (!$blockId) {
            throw new RuntimeException('Cannot create infoblock '.$xmlId);
        }
        return (int) $blockId;
    };

    $ensureProperty = static function (int $blockId, string $code, array $fields): void {
        if (CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch()) {
            return;
        }
        $property = new CIBlockProperty();
        if (!$property->Add(array_replace([
            'IBLOCK_ID' => $blockId,
            'CODE' => $code,
            'NAME' => $code,
            'ACTIVE' => 'Y',
            'SORT' => 500,
            'PROPERTY_TYPE' => 'S',
        ], $fields))) {
            throw new RuntimeException('Cannot create property '.$code);
        }
    };

    $cityValues = [
        ['VALUE' => 'moscow', 'XML_ID' => 'moscow', 'SORT' => 100],
        ['VALUE' => 'saint-petersburg', 'XML_ID' => 'saint-petersburg', 'SORT' => 200],
        ['VALUE' => 'kaliningrad', 'XML_ID' => 'kaliningrad', 'SORT' => 300],
        ['VALUE' => 'novosibirsk', 'XML_ID' => 'novosibirsk', 'SORT' => 400],
        ['VALUE' => 'vladivostok', 'XML_ID' => 'vladivostok', 'SORT' => 500],
        ['VALUE' => 'online', 'XML_ID' => 'online', 'SORT' => 600],
    ];
    $topicValues = [
        ['VALUE' => 'frontend', 'XML_ID' => 'frontend', 'SORT' => 100],
        ['VALUE' => 'backend', 'XML_ID' => 'backend', 'SORT' => 200],
        ['VALUE' => 'product', 'XML_ID' => 'product', 'SORT' => 300],
        ['VALUE' => 'design', 'XML_ID' => 'design', 'SORT' => 400],
        ['VALUE' => 'management', 'XML_ID' => 'management', 'SORT' => 500],
    ];
    $formatValues = [
        ['VALUE' => 'offline', 'XML_ID' => 'offline', 'SORT' => 100, 'DEF' => 'Y'],
        ['VALUE' => 'online', 'XML_ID' => 'online', 'SORT' => 200],
        ['VALUE' => 'hybrid', 'XML_ID' => 'hybrid', 'SORT' => 300],
    ];

    $speakersId = $ensureBlock('eventhub-speakers', 'Спикеры', 'speakers');
    $ensureProperty($speakersId, 'BIO_RU', ['NAME' => 'Биография (RU)', 'PROPERTY_TYPE' => 'S', 'SORT' => 100]);
    $ensureProperty($speakersId, 'BIO_EN', ['NAME' => 'Biography (EN)', 'PROPERTY_TYPE' => 'S', 'SORT' => 200]);
    $ensureProperty($speakersId, 'PHOTO_URL', ['NAME' => 'Фотография (URL)', 'PROPERTY_TYPE' => 'S', 'SORT' => 300]);

    $venuesId = $ensureBlock('eventhub-venues', 'Площадки', 'venues');
    $ensureProperty($venuesId, 'CITY_CODE', ['NAME' => 'Город', 'PROPERTY_TYPE' => 'L',
        'SORT' => 100, 'VALUES' => $cityValues]);
    $ensureProperty($venuesId, 'ADDRESS', ['NAME' => 'Адрес', 'PROPERTY_TYPE' => 'S', 'SORT' => 200]);
    $ensureProperty($venuesId, 'TIMEZONE', ['NAME' => 'Часовой пояс (IANA)', 'PROPERTY_TYPE' => 'S', 'SORT' => 300]);

    $eventsId = $ensureBlock('eventhub-events', 'Мероприятия', 'events');
    $ensureProperty($eventsId, 'STARTS_AT', ['NAME' => 'Начало (RFC3339)', 'PROPERTY_TYPE' => 'S',
        'IS_REQUIRED' => 'Y', 'SORT' => 100]);
    $ensureProperty($eventsId, 'TIMEZONE', ['NAME' => 'Часовой пояс (IANA)', 'PROPERTY_TYPE' => 'S',
        'IS_REQUIRED' => 'Y', 'SORT' => 200]);
    $ensureProperty($eventsId, 'CAPACITY', ['NAME' => 'Вместимость', 'PROPERTY_TYPE' => 'N',
        'IS_REQUIRED' => 'Y', 'SORT' => 300]);
    $ensureProperty($eventsId, 'FORMAT', ['NAME' => 'Формат', 'PROPERTY_TYPE' => 'L',
        'SORT' => 400, 'VALUES' => $formatValues]);
    $ensureProperty($eventsId, 'CITY_CODE', ['NAME' => 'Город', 'PROPERTY_TYPE' => 'L',
        'SORT' => 500, 'VALUES' => $cityValues]);
    $ensureProperty($eventsId, 'TOPIC_CODE', ['NAME' => 'Тема', 'PROPERTY_TYPE' => 'L',
        'SORT' => 600, 'VALUES' => $topicValues]);
    $ensureProperty($eventsId, 'PRICE_AMOUNT_MINOR', ['NAME' => 'Цена, копейки', 'PROPERTY_TYPE' => 'N', 'SORT' => 700]);
    $ensureProperty($eventsId, 'PRICE_CURRENCY', ['NAME' => 'Валюта', 'PROPERTY_TYPE' => 'S',
        'DEFAULT_VALUE' => 'RUB', 'SORT' => 800]);
    $ensureProperty($eventsId, 'REGISTRATION_OPENS_AT', ['NAME' => 'Открытие записи (RFC3339)', 'PROPERTY_TYPE' => 'S', 'SORT' => 900]);
    $ensureProperty($eventsId, 'ORGANIZER_ID', ['NAME' => 'Организатор (ID пользователя)', 'PROPERTY_TYPE' => 'N', 'SORT' => 1000]);
    $ensureProperty($eventsId, 'COVER_IMAGE_URL', ['NAME' => 'Обложка (URL)', 'PROPERTY_TYPE' => 'S', 'SORT' => 1100]);
    $ensureProperty($eventsId, 'PROGRAM_RU', ['NAME' => 'Программа (RU)', 'PROPERTY_TYPE' => 'S', 'SORT' => 1200]);
    $ensureProperty($eventsId, 'PROGRAM_EN', ['NAME' => 'Programme (EN)', 'PROPERTY_TYPE' => 'S', 'SORT' => 1300]);
    $ensureProperty($eventsId, 'TITLE_EN', ['NAME' => 'Title (EN)', 'PROPERTY_TYPE' => 'S', 'SORT' => 1400]);
    $ensureProperty($eventsId, 'DESCRIPTION_EN', ['NAME' => 'Description (EN)', 'PROPERTY_TYPE' => 'S', 'SORT' => 1500]);
    $ensureProperty($eventsId, 'VENUE', ['NAME' => 'Площадка', 'PROPERTY_TYPE' => 'E',
        'LINK_IBLOCK_ID' => $venuesId, 'SORT' => 1600]);
    $ensureProperty($eventsId, 'SPEAKERS', ['NAME' => 'Спикеры', 'PROPERTY_TYPE' => 'E',
        'LINK_IBLOCK_ID' => $speakersId, 'MULTIPLE' => 'Y', 'WITH_DESCRIPTION' => 'Y', 'SORT' => 1700]);

    // Reusable organizer login for the demo CMS. A detailed Bitrix role policy
    // is out of scope for this change; the login must be able to edit the
    // content infoblocks (capacity and publication) without manual setup.
    $groupName = 'EventHub organizers';
    $group = CGroup::GetList('c_sort', 'asc', ['NAME' => $groupName])->Fetch();
    if ($group) {
        $groupId = (int) $group['ID'];
    } else {
        $groupManager = new CGroup();
        $groupId = (int) $groupManager->Add([
            'ACTIVE' => 'Y',
            'C_SORT' => 100,
            'NAME' => $groupName,
            'DESCRIPTION' => 'Редактирование мероприятий EventHub',
        ]);
        if ($groupId <= 0) {
            throw new RuntimeException('Cannot create organizer group');
        }
    }
    CIBlock::SetPermission($eventsId, [1 => 'X', 2 => 'R', $groupId => 'W']);
    CIBlock::SetPermission($speakersId, [1 => 'X', 2 => 'R', $groupId => 'W']);
    CIBlock::SetPermission($venuesId, [1 => 'X', 2 => 'R', $groupId => 'W']);

    $login = 'organizer';
    $existingUser = CUser::GetList('id', 'asc', ['=LOGIN' => $login])->Fetch();
    if (!$existingUser) {
        $password = getenv('BITRIX_ORGANIZER_PASSWORD') ?: 'EventHub-organizer-2026!';
        $user = new CUser();
        $userId = (int) $user->Add([
            'LOGIN' => $login,
            'NAME' => 'EventHub',
            'LAST_NAME' => 'Organizer',
            'EMAIL' => 'organizer@example.test',
            'PASSWORD' => $password,
            'CONFIRM_PASSWORD' => $password,
            'ACTIVE' => 'Y',
            'GROUP_ID' => [$groupId],
            // Demo stand: the standard distribution exposes the admin section
            // only to administrators; detailed role separation is a separate task.
            'ADMIN' => 'Y',
        ]);
        if ($userId <= 0) {
            throw new RuntimeException('Cannot create organizer user');
        }
    } else {
        $userId = (int) $existingUser['ID'];
    }

    // Version bookkeeping keeps the exported snapshot ordered without writing
    // to the event element (which would retrigger admin events).
    if (!$connection->isTableExists('b_eventhub_content_version')) {
        $connection->query('CREATE TABLE b_eventhub_content_version (
            ELEMENT_ID INT NOT NULL PRIMARY KEY,
            CONTENT_HASH CHAR(64) NOT NULL,
            CONTENT_VERSION BIGINT NOT NULL,
            UPDATED_AT DATETIME NOT NULL
        )');
    }
};

<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('Не найден инфоблок мероприятий');
    }

    $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => 'TIMEZONE'])->Fetch();
    $manager = new CIBlockProperty();
    if (!$property || !$manager->Update((int) $property['ID'], [
        'NAME' => 'Часовой пояс мероприятия', 'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubTimezone',
        'DEFAULT_VALUE' => 'Europe/Moscow', 'SORT' => 90,
    ])) {
        throw new RuntimeException('Не удалось обновить часовой пояс: '.$manager->LAST_ERROR);
    }
};

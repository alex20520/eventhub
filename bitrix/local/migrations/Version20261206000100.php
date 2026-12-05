<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('Не найден инфоблок мероприятий');
    }

    foreach (['STARTS_AT' => 'Начало мероприятия', 'ENDS_AT' => 'Окончание мероприятия', 'REGISTRATION_OPENS_AT' => 'Открытие записи'] as $code => $name) {
        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => $code])->Fetch();
        $manager = new CIBlockProperty();
        if (!$property || !$manager->Update((int) $property['ID'], ['NAME' => $name, 'USER_TYPE' => 'EventHubDateTime', 'PROPERTY_TYPE' => 'S'])) {
            throw new RuntimeException('Не удалось обновить '.$code.': '.$manager->LAST_ERROR);
        }
    }
};

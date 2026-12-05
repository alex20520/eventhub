<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('Не найден инфоблок мероприятий');
    }

    $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => 'PRICE_AMOUNT_MINOR'])->Fetch();
    $manager = new CIBlockProperty();
    if (!$property || !$manager->Update((int) $property['ID'], [
        'NAME' => 'Цена в рублях', 'PROPERTY_TYPE' => 'N', 'USER_TYPE' => 'EventHubRublePrice',
    ])) {
        throw new RuntimeException('Не удалось обновить поле цены: '.$manager->LAST_ERROR);
    }
};

<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('Не найден инфоблок мероприятий');
    }

    $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => 'PRICE_CURRENCY'])->Fetch();
    $manager = new CIBlockProperty();
    if (!$property || !$manager->Update((int) $property['ID'], ['ACTIVE' => 'N'])) {
        throw new RuntimeException('Не удалось скрыть поле валюты: '.$manager->LAST_ERROR);
    }
};

<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('eventhub-events infoblock is missing');
    }
    if (CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => 'PROGRAMME_ITEMS'])->Fetch()) {
        return;
    }
    $property = new CIBlockProperty();
    if (!$property->Add([
        'IBLOCK_ID' => $block['ID'],
        'CODE' => 'PROGRAMME_ITEMS',
        'NAME' => 'Программа мероприятия',
        'ACTIVE' => 'Y',
        'SORT' => 1150,
        'PROPERTY_TYPE' => 'S',
        'USER_TYPE' => 'EventHubProgramme',
        'DEFAULT_VALUE' => 'null',
        'MULTIPLE' => 'N',
        'IS_REQUIRED' => 'N',
    ])) {
        throw new RuntimeException('Cannot create PROGRAMME_ITEMS: '.$property->LAST_ERROR);
    }
};

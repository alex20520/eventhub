<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('eventhub-events infoblock is missing');
    }
    if (CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => 'ENDS_AT'])->Fetch()) {
        return;
    }
    $property = new CIBlockProperty();
    if (!$property->Add([
        'IBLOCK_ID' => $block['ID'], 'CODE' => 'ENDS_AT', 'NAME' => 'Окончание (RFC3339)',
        'ACTIVE' => 'Y', 'SORT' => 150, 'PROPERTY_TYPE' => 'S', 'IS_REQUIRED' => 'N',
    ])) {
        throw new RuntimeException('Cannot create ENDS_AT: '.$property->LAST_ERROR);
    }
};

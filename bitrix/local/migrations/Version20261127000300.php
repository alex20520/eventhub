<?php

declare(strict_types=1);

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('eventhub-events infoblock is missing');
    }
    foreach (['PROGRAM_RU', 'PROGRAM_EN'] as $code) {
        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $block['ID'], 'CODE' => $code])->Fetch();
        if (!$property) {
            throw new RuntimeException('Missing legacy property '.$code);
        }
        // Inactive properties are retained by the CMS, but excluded from form saves.
        $manager = new CIBlockProperty();
        if (!$manager->Update((int) $property['ID'], ['ACTIVE' => 'N'])) {
            throw new RuntimeException('Cannot hide '.$code.': '.$manager->LAST_ERROR);
        }
    }
};

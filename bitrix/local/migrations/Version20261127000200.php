<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\ProgrammeItems;

return static function (): void {
    $block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
    if (!$block) {
        throw new RuntimeException('eventhub-events infoblock is missing');
    }
    $blockId = (int) $block['ID'];
    $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => 'PROGRAMME_ITEMS'])->Fetch();
    if (!$property) {
        throw new RuntimeException('PROGRAMME_ITEMS property is missing');
    }
    $propertyId = (int) $property['ID'];
    $connection = Application::getConnection();
    $rows = $connection->query(
        "SELECT IBLOCK_ELEMENT_ID, VALUE FROM b_iblock_element_property WHERE IBLOCK_PROPERTY_ID={$propertyId} ORDER BY ID",
    );
    $byElement = [];
    while ($row = $rows->fetch()) {
        $byElement[(int) $row['IBLOCK_ELEMENT_ID']][] = ['VALUE' => (string) $row['VALUE']];
    }
    // Validate every old document before changing the property definition.
    $programmes = [];
    foreach ($byElement as $elementId => $values) {
        $programmes[$elementId] = ProgrammeItems::fromStorage($values);
    }
    $manager = new CIBlockProperty();
    if (!$manager->Update($propertyId, ['MULTIPLE' => 'Y', 'MULTIPLE_CNT' => 1])) {
        throw new RuntimeException('Cannot enable programme item storage: '.$manager->LAST_ERROR);
    }
    $connection->startTransaction();
    try {
        foreach ($programmes as $elementId => $items) {
            CIBlockElement::SetPropertyValuesEx($elementId, $blockId, [
                'PROGRAMME_ITEMS' => ProgrammeItems::storageValues($items),
            ]);
            $stored = $connection->query(
                "SELECT VALUE FROM b_iblock_element_property WHERE IBLOCK_PROPERTY_ID={$propertyId}"
                ." AND IBLOCK_ELEMENT_ID={$elementId} ORDER BY ID",
            )->fetchAll();
            if (ProgrammeItems::fromStorage($stored) !== $items) {
                throw new RuntimeException('Programme migration round-trip failed for event '.$elementId);
            }
        }
        $connection->commitTransaction();
    } catch (Throwable $exception) {
        $connection->rollbackTransaction();
        throw $exception;
    }
};

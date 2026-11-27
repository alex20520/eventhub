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
        "SELECT ID, IBLOCK_ELEMENT_ID, VALUE, DESCRIPTION FROM b_iblock_element_property WHERE IBLOCK_PROPERTY_ID={$propertyId} ORDER BY ID",
    );
    $byElement = [];
    while ($row = $rows->fetch()) {
        $byElement[(int) $row['IBLOCK_ELEMENT_ID']][] = $row;
    }
    $manager = new CIBlockProperty();
    if (!$manager->Update($propertyId, ['WITH_DESCRIPTION' => 'Y'])) {
        throw new RuntimeException('Cannot enable programme positions: '.$manager->LAST_ERROR);
    }
    $connection->startTransaction();
    try {
        foreach ($byElement as $elementId => $values) {
            $items = ProgrammeItems::fromStorage($values);
            foreach ($values as $position => $value) {
                $description = $items === null || $items === [] ? '' : (string) $position;
                $valueId = (int) $value['ID'];
                $connection->query("UPDATE b_iblock_element_property SET DESCRIPTION='{$description}' WHERE ID={$valueId}");
            }
        }
        $connection->commitTransaction();
    } catch (Throwable $exception) {
        $connection->rollbackTransaction();
        throw $exception;
    }
};

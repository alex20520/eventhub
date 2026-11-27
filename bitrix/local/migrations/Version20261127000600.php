<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use EventHub\Content\ContentTexts;

return static function (): void {
    $connection = Application::getConnection();
    $definitions = [
        'eventhub-events' => [
            'TITLE_EN' => ['Название (EN)', false, true],
            'PREVIEW_TEXT_EN' => ['Краткое описание (EN)', false, true],
            'DESCRIPTION_EN' => ['Текст мероприятия (EN)', true, true],
        ],
        'eventhub-speakers' => [
            'NAME_EN' => ['Имя спикера (EN)', false, true],
            'BIO_RU' => ['Биография (RU)', true, false],
            'BIO_EN' => ['Биография (EN)', true, true],
        ],
        'eventhub-venues' => [
            'NAME_EN' => ['Название площадки (EN)', false, true],
            'ADDRESS' => ['Адрес (RU)', false, false],
            'ADDRESS_EN' => ['Адрес (EN)', false, true],
        ],
    ];
    foreach ($definitions as $xmlId => $properties) {
        $block = CIBlock::GetList([], ['XML_ID' => $xmlId])->Fetch();
        if (!$block) {
            throw new RuntimeException($xmlId.' infoblock is missing');
        }
        $blockId = (int) $block['ID'];
        if ($xmlId === 'eventhub-events') {
            $fields = CIBlock::GetFields($blockId);
            $fields['PREVIEW_TEXT']['NAME'] = 'Краткое описание (RU)';
            $fields['DETAIL_TEXT']['NAME'] = 'Текст мероприятия (RU)';
            CIBlock::SetFields($blockId, $fields);
        }
        $elements = [];
        $rows = CIBlockElement::GetList([], ['IBLOCK_ID' => $blockId], false, false, ['ID']);
        while ($element = $rows->Fetch()) {
            $elements[] = (int) $element['ID'];
        }
        foreach ($properties as $code => [$name, $long, $english]) {
            $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch();
            $manager = new CIBlockProperty();
            $settings = [
                'NAME' => $name, 'PROPERTY_TYPE' => 'S', 'ACTIVE' => 'Y',
                'USER_TYPE' => $long ? 'EventHubLongText' : 'EventHubText',
                'MULTIPLE' => $long ? 'Y' : 'N', 'WITH_DESCRIPTION' => $long ? 'Y' : 'N',
                'IS_REQUIRED' => 'N',
                'DEFAULT_VALUE' => '',
            ];
            if ($property) {
                $propertyId = (int) $property['ID'];
                if (!$manager->Update($propertyId, $settings)) {
                    throw new RuntimeException('Cannot update '.$code.': '.$manager->LAST_ERROR);
                }
            } else {
                $propertyId = (int) $manager->Add($settings + ['IBLOCK_ID' => $blockId, 'CODE' => $code]);
                if (!$propertyId) {
                    throw new RuntimeException('Cannot add '.$code.': '.$manager->LAST_ERROR);
                }
            }
            $modeId = null;
            if ($english) {
                $mode = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code.'_INHERIT'])->Fetch();
                $modeId = $mode ? (int) $mode['ID'] : (int) $manager->Add([
                    'IBLOCK_ID' => $blockId, 'CODE' => $code.'_INHERIT', 'NAME' => $name.': перевод',
                    'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubInherit', 'ACTIVE' => 'Y',
                    'MULTIPLE' => 'N', 'DEFAULT_VALUE' => 'Y', 'IS_REQUIRED' => 'N',
                ]);
                if (!$modeId) {
                    throw new RuntimeException('Cannot add inheritance mode for '.$code.': '.$manager->LAST_ERROR);
                }
            }
            foreach ($elements as $elementId) {
                $stored = $connection->query(
                    "SELECT VALUE, DESCRIPTION FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID={$elementId} AND IBLOCK_PROPERTY_ID={$propertyId} ORDER BY ID",
                )->fetchAll();
                $text = null;
                if ($stored !== []) {
                    $text = str_starts_with($stored[0]['DESCRIPTION'] ?? '', 'text:')
                        ? ContentTexts::fromStorage($stored) : $stored[0]['VALUE'];
                    ContentTexts::validate($text, ContentTexts::limit($code), $code);
                }
                if ($long && $stored !== [] && !str_starts_with($stored[0]['DESCRIPTION'] ?? '', 'text:')) {
                    CIBlockElement::SetPropertyValuesEx($elementId, $blockId, [$code => ContentTexts::storageValues($text ?? '')]);
                    $roundTrip = $connection->query(
                        "SELECT VALUE, DESCRIPTION FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID={$elementId} AND IBLOCK_PROPERTY_ID={$propertyId} ORDER BY ID",
                    )->fetchAll();
                    if (ContentTexts::fromStorage($roundTrip) !== $text) {
                        throw new RuntimeException('Long text migration changed '.$code.' for '.$elementId);
                    }
                }
                if ($modeId !== null) {
                    $existingMode = $connection->query(
                        "SELECT VALUE FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID={$elementId} AND IBLOCK_PROPERTY_ID={$modeId}",
                    )->fetch();
                    if (!$existingMode) {
                        CIBlockElement::SetPropertyValuesEx($elementId, $blockId, [$code.'_INHERIT' => $text !== null && $text !== '' ? 'N' : 'Y']);
                    }
                }
            }
        }
    }
};

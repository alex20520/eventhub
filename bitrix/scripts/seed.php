<?php

declare(strict_types=1);
require __DIR__.'/bootstrap.php';

$block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
if (!$block) {
    throw new RuntimeException('Event schema is missing. Run migrations before seed.');
}
$blockId = (int) $block['ID'];
$existing = CIBlockElement::GetList([], ['IBLOCK_ID' => $blockId, '=XML_ID' => 'eventhub-demo'], false, false, ['ID'])->Fetch();
if (!$existing) {
    $element = new CIBlockElement();
    $id = $element->Add(['IBLOCK_ID' => $blockId, 'XML_ID' => 'eventhub-demo', 'CODE' => 'frontend-meetup',
        'ACTIVE' => 'Y', 'NAME' => 'Frontend Meetup',
        'DETAIL_TEXT' => 'Тестовое мероприятие EventHub. Контент редактируется в Битриксе.',
        'DETAIL_TEXT_TYPE' => 'text', 'PROPERTY_VALUES' => [
            'STARTS_AT' => '2026-12-15T18:00:00+03:00', 'TIMEZONE' => 'Europe/Moscow', 'CAPACITY' => 100,
        ]]);
    if (!$id) {
        throw new RuntimeException('Cannot create demo event');
    }
} else {
    $id = $existing['ID'];
}
echo 'Bitrix event sourceId='.$id."\n";

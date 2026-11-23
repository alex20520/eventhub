<?php

declare(strict_types=1);

use Bitrix\Main\Application;

require dirname(__DIR__).'/bootstrap.php';

$action = $argv[1] ?? '';
if ($action === 'retry') {
    $after = (int) ($argv[2] ?? 0);
    $row = Application::getConnection()->query(
        "SELECT ID FROM b_eventhub_content_outbox WHERE ID > {$after} AND ATTEMPTS > 0 ORDER BY ID LIMIT 1",
    )->fetch();
    exit($row ? 0 : 1);
}
if ($action === 'last-id') {
    echo Application::getConnection()->query('SELECT COALESCE(MAX(ID), 0) AS LAST_ID FROM b_eventhub_content_outbox')->fetch()['LAST_ID'];
    exit(0);
}

$fixtures = [
    'speaker' => ['eventhub-speakers', 'eventhub-speaker-anna', 'BIO_RU', 'SPEAKERS'],
    'venue' => ['eventhub-venues', 'eventhub-venue-moscow', 'ADDRESS', 'VENUE'],
];
$fixture = $fixtures[$argv[2] ?? ''] ?? null;
if ($fixture === null || !in_array($action, ['get', 'set'], true)) {
    fwrite(STDERR, "Usage: delivery-probe.php get|set speaker|venue [base64-value]\n");
    exit(1);
}

[$blockXmlId, $elementXmlId, $code, $relation] = $fixture;
$block = CIBlock::GetList([], ['XML_ID' => $blockXmlId])->Fetch();
$eventBlock = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
$element = CIBlockElement::GetList([], ['IBLOCK_ID' => (int) $block['ID'], '=XML_ID' => $elementXmlId], false, false, ['ID'])->Fetch();
if (!$element || !$eventBlock) {
    throw new RuntimeException('Delivery fixture is missing');
}
$blockId = (int) $block['ID'];
$elementId = (int) $element['ID'];
if ($action === 'set') {
    $value = base64_decode($argv[3] ?? '', true);
    if ($value === false) {
        throw new RuntimeException('Invalid fixture value');
    }
    CIBlockElement::SetPropertyValuesEx($elementId, $blockId, [$code => $value]);
}

$property = CIBlockElement::GetProperty($blockId, $elementId, 'sort', 'asc', ['CODE' => $code])->Fetch();
$events = CIBlockElement::GetList(['ID' => 'ASC'], [
    'IBLOCK_ID' => (int) $eventBlock['ID'],
    'PROPERTY_'.$relation => $elementId,
    'ACTIVE' => 'Y',
    'CHECK_PERMISSIONS' => 'N',
], false, false, ['ID']);
$sourceIds = [];
while ($event = $events->Fetch()) {
    $sourceIds[] = (string) $event['ID'];
}
echo json_encode([
    'value' => base64_encode((string) ($property['VALUE'] ?? '')),
    'sourceIds' => $sourceIds,
], JSON_THROW_ON_ERROR);

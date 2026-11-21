<?php

declare(strict_types=1);

require dirname(__DIR__).'/bootstrap.php';

/**
 * Acceptance scenario AC-F08-RELATED-CONTENT-01: editing a shared object or an
 * editorial field revises exactly the linked event snapshots, keeps unrelated
 * events untouched, and a repeat export is stable. Also leaves an editorial
 * change on the demo event so the repeat-seed check can prove idempotency.
 */

use Bitrix\Main\Loader;

if (!Loader::includeModule('iblock')) {
    throw new RuntimeException('iblock module is not installed');
}

$repository = new \EventHub\Content\EventRepository();
$failures = [];
$fail = static function (string $message) use (&$failures): void {
    $failures[] = $message;
    echo 'FAIL: '.$message."\n";
};

$elementByXmlId = static function (string $block, string $xmlId): array {
    $blockId = (int) CIBlock::GetList([], ['XML_ID' => $block])->Fetch()['ID'];
    $row = CIBlockElement::GetList([], ['IBLOCK_ID' => $blockId, '=XML_ID' => $xmlId], false, false, ['ID'])->Fetch();
    if (!$row) {
        throw new RuntimeException("Seed element {$xmlId} is missing");
    }

    return (array) $row;
};

$versions = static function (array $items): array {
    $map = [];
    foreach ($items as $item) {
        $map[$item['sourceId']] = $item['sourceVersion'];
        foreach ($item['speakers'] as $speaker) {
            $map['speaker:'.$speaker['sourceId']] = $speaker['sourceVersion'];
        }
        if (null !== $item['venue']) {
            $map['venue:'.$item['venue']['sourceId']] = $item['venue']['sourceVersion'];
        }
    }

    return $map;
};

$exportByTitle = static function (array $items): array {
    $map = [];
    foreach ($items as $item) {
        $map[$item['translations']['ru']['title']] = $item;
    }

    return $map;
};

/**
 * CIBlockElement::Update() with PROPERTY_VALUES replaces the whole property
 * set, so an editorial edit must pass back every current value and change
 * only the targeted codes.
 *
 * @param array{fields?: array<string, mixed>, properties: array<string, mixed>} $changes
 */
$editElement = static function (int $elementId, array $changes) use (&$fail): void {
    // All interpolated values are integers produced by the caller.
    $connection = \Bitrix\Main\Application::getConnection();
    $result = $connection->query(
        'SELECT p.CODE, p.PROPERTY_TYPE, p.MULTIPLE, e.VALUE, e.VALUE_ENUM'
        .' FROM b_iblock_element_property e JOIN b_iblock_property p ON p.ID = e.IBLOCK_PROPERTY_ID'
        .' WHERE e.IBLOCK_ELEMENT_ID = '.$elementId.' ORDER BY e.ID',
    );
    $values = [];
    while ($row = $result->fetch()) {
        $code = (string) $row['CODE'];
        if ($row['MULTIPLE'] === 'Y') {
            $values[$code][] = (int) $row['VALUE'];

            continue;
        }
        $isList = $row['PROPERTY_TYPE'] === 'L';
        $value = $isList && !preg_match('/^\d+$/', (string) $row['VALUE']) ? (string) $row['VALUE_ENUM'] : (string) $row['VALUE'];
        if ($isList || $row['PROPERTY_TYPE'] === 'E') {
            $values[$code] = (int) $value;
        } else {
            $values[$code] = $value;
        }
    }
    foreach ($changes['properties'] as $code => $value) {
        $values[$code] = $value;
    }

    $element = new CIBlockElement();
    if (!$element->Update($elementId, array_merge($changes['fields'] ?? [], ['PROPERTY_VALUES' => $values]))) {
        throw new RuntimeException('Cannot update element '.$elementId.': '.implode('; ', $element->getErrorsAsArray()));
    }
};

$dmitry = $elementByXmlId('eventhub-speakers', 'eventhub-speaker-dmitry');
$moscow = $elementByXmlId('eventhub-venues', 'eventhub-venue-moscow');
$demo = $elementByXmlId('eventhub-events', 'eventhub-demo');

$before = $versions($repository->export());

// 1. Edit Dmitry (linked to "Backend Conference" only).
$editElement((int) $dmitry['ID'], ['properties' => ['BIO_RU' => 'Архитектор бэкенда. Правка для проверки версий общего объекта.']]);
$afterDmitry = $repository->export();
$mapBefore = $before;
$mapNow = $versions($afterDmitry);

if (($mapNow['speaker:'.$dmitry['ID']] ?? 0) !== ($mapBefore['speaker:'.$dmitry['ID']] ?? 0) + 1) {
    $fail('Dmitry version must increase by one');
}
$byTitle = $exportByTitle($afterDmitry);
if (!isset($byTitle['Backend Conference'])) {
    $fail('Backend Conference snapshot is missing after the Dmitry edit');
}
$paidId = (string) ($byTitle['Backend Conference']['sourceId'] ?? '');
if (($mapNow[$paidId] ?? 0) !== ($mapBefore[$paidId] ?? 0) + 1) {
    $fail('the event linked to Dmitry must get a new version');
}
foreach (['Frontend Meetup', 'Design Sprint'] as $unlinkedTitle) {
    $id = (string) $byTitle[$unlinkedTitle]['sourceId'];
    if (($mapNow[$id] ?? 0) !== ($mapBefore[$id] ?? 0)) {
        $fail("unlinked event \"{$unlinkedTitle}\" must not change when Dmitry is edited");
    }
}

// 2. Edit the Moscow venue (linked to "Frontend Meetup" only).
$editElement((int) $moscow['ID'], ['properties' => ['ADDRESS' => 'Москва, ул. Лесная, 7к1']]);
$afterVenue = $repository->export();
$mapBefore2 = $versions($afterDmitry);
$mapNow2 = $versions($afterVenue);
$byTitle2 = $exportByTitle($afterVenue);

if (($mapNow2['venue:'.$moscow['ID']] ?? 0) !== ($mapBefore2['venue:'.$moscow['ID']] ?? 0) + 1) {
    $fail('Moscow venue version must increase by one');
}
$demoId = (string) $byTitle2['Frontend Meetup']['sourceId'];
if (($mapNow2[$demoId] ?? 0) !== ($mapBefore2[$demoId] ?? 0) + 1) {
    $fail('the event linked to the Moscow venue must get a new version');
}
foreach (['Backend Conference', 'Design Sprint'] as $unlinkedTitle) {
    $id = (string) $byTitle2[$unlinkedTitle]['sourceId'];
    if (($mapNow2[$id] ?? 0) !== ($mapBefore2[$id] ?? 0)) {
        $fail("unlinked event \"{$unlinkedTitle}\" must not change when the venue is edited");
    }
}

// 3. Editorial change on the demo event itself (kept by the repeat-seed check).
$editElement((int) $demo['ID'], ['fields' => ['NAME' => 'Frontend Meetup (edited)'], 'properties' => ['CAPACITY' => 120]]);
$afterEdit = $repository->export();
$byTitle3 = $exportByTitle($afterEdit);
if (!isset($byTitle3['Frontend Meetup (edited)']) || 120 !== ($byTitle3['Frontend Meetup (edited)']['capacity'] ?? null)) {
    $fail('the demo event must reflect the editorial change');
}
$mapBefore3 = $versions($afterVenue);
$mapNow3 = $versions($afterEdit);
if (($mapNow3[$demoId] ?? 0) !== ($mapBefore3[$demoId] ?? 0) + 1) {
    $fail('the demo event must get a new version after its own edit');
}

// 4. A repeat export is stable.
$stable = $repository->export();
if (json_encode($afterEdit, JSON_UNESCAPED_UNICODE) !== json_encode($stable, JSON_UNESCAPED_UNICODE)) {
    $fail('repeat export must be byte-identical');
}

if ($failures !== []) {
    echo 'Related-content checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Related-content checks passed (dmitry={$dmitry['ID']} moscow={$moscow['ID']} demo={$demo['ID']})\n";

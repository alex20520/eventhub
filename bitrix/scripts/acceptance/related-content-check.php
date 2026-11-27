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

$exportById = static function (array $items): array {
    $map = [];
    foreach ($items as $item) {
        $map[$item['sourceId']] = $item;
    }

    return $map;
};

/**
 * Update only the targeted properties. Unrelated storage rows, chunk metadata
 * and relation order must survive without being decoded or rewritten.
 *
 * @param array{fields?: array<string, mixed>, properties: array<string, mixed>} $changes
 */
$editElement = static function (int $elementId, array $changes) use (&$fail): void {
    $connection = \Bitrix\Main\Application::getConnection();
    $untouchedStorage = static function () use ($connection, $elementId, $changes): array {
        $result = $connection->query(
            'SELECT e.ID, p.CODE, e.VALUE, e.VALUE_ENUM, e.DESCRIPTION'
            .' FROM b_iblock_element_property e JOIN b_iblock_property p ON p.ID = e.IBLOCK_PROPERTY_ID'
            .' WHERE e.IBLOCK_ELEMENT_ID = '.$elementId.' ORDER BY e.ID',
        );
        $rows = [];
        while ($row = $result->fetch()) {
            if (!array_key_exists($row['CODE'], $changes['properties'])) {
                $rows[] = $row;
            }
        }

        return $rows;
    };
    $before = $untouchedStorage();
    $blockId = (int) CIBlockElement::GetIBlockByID($elementId);
    $values = $changes['properties'];
    foreach ($values as $code => &$value) {
        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch();
        if ($property && $property['USER_TYPE'] === 'EventHubLongText') {
            $value = \EventHub\Content\ContentTexts::storageValues($value);
        }
    }
    unset($value);
    if ($values !== []) {
        CIBlockElement::SetPropertyValuesEx($elementId, $blockId, $values);
    }
    if (!empty($changes['fields'])) {
        $element = new CIBlockElement();
        if (!$element->Update($elementId, $changes['fields'])) {
            throw new RuntimeException('Cannot update element '.$elementId.': '.implode('; ', $element->getErrorsAsArray()));
        }
    }
    if ($before !== $untouchedStorage()) {
        $fail('unrelated property storage changed on element '.$elementId);
    }
};

// Ignore only version counters; every other nested field must match exactly.
$contentOnly = static function (array $value) use (&$contentOnly): array {
    unset($value['sourceVersion']);
    foreach ($value as &$field) {
        if (is_array($field)) {
            $field = $contentOnly($field);
        }
    }
    unset($field);

    return $value;
};
$expectContent = static function (array $expected, array $actual) use ($contentOnly, $fail): void {
    if ($contentOnly($expected) !== $contentOnly($actual)) {
        $fail('export changed content other than the targeted editorial fields');
    }
};

$dmitry = $elementByXmlId('eventhub-speakers', 'eventhub-speaker-dmitry');
$moscow = $elementByXmlId('eventhub-venues', 'eventhub-venue-moscow');
$demo = $elementByXmlId('eventhub-events', 'eventhub-demo');
$paid = $elementByXmlId('eventhub-events', 'eventhub-paid');
$unpublished = $elementByXmlId('eventhub-events', 'eventhub-unpublished');
$demoId = (string) $demo['ID'];
$paidId = (string) $paid['ID'];
$unpublishedId = (string) $unpublished['ID'];

$initial = $repository->export();
$before = $versions($initial);

// 1. Edit Dmitry (linked to "Backend Conference" only).
$bio = str_repeat('Б', 8001).' Правка для проверки версий общего объекта.';
$editElement((int) $dmitry['ID'], ['properties' => ['BIO_RU' => $bio]]);
$afterDmitry = $repository->export();
$mapBefore = $before;
$mapNow = $versions($afterDmitry);

if (($mapNow['speaker:'.$dmitry['ID']] ?? 0) !== ($mapBefore['speaker:'.$dmitry['ID']] ?? 0) + 1) {
    $fail('Dmitry version must increase by one');
}
$byId = $exportById($afterDmitry);
if (!isset($byId[$paidId])) {
    $fail('Backend Conference snapshot is missing after the Dmitry edit');
}
if (($mapNow[$paidId] ?? 0) !== ($mapBefore[$paidId] ?? 0) + 1) {
    $fail('the event linked to Dmitry must get a new version');
}
foreach ([$demoId, $unpublishedId] as $id) {
    if (($mapNow[$id] ?? 0) !== ($mapBefore[$id] ?? 0)) {
        $fail("unlinked event {$id} must not change when Dmitry is edited");
    }
}
$expected = $initial;
foreach ($expected as &$item) {
    foreach ($item['speakers'] as &$speaker) {
        if ($speaker['sourceId'] === (string) $dmitry['ID']) {
            $speaker['bioRu'] = $bio;
        }
    }
    unset($speaker);
}
unset($item);
$expectContent($expected, $afterDmitry);

// 2. Edit the Moscow venue (linked to "Frontend Meetup" only).
$editElement((int) $moscow['ID'], ['properties' => ['ADDRESS' => 'Москва, ул. Лесная, 7к1']]);
$afterVenue = $repository->export();
$mapBefore2 = $versions($afterDmitry);
$mapNow2 = $versions($afterVenue);

if (($mapNow2['venue:'.$moscow['ID']] ?? 0) !== ($mapBefore2['venue:'.$moscow['ID']] ?? 0) + 1) {
    $fail('Moscow venue version must increase by one');
}
if (($mapNow2[$demoId] ?? 0) !== ($mapBefore2[$demoId] ?? 0) + 1) {
    $fail('the event linked to the Moscow venue must get a new version');
}
foreach ([$paidId, $unpublishedId] as $id) {
    if (($mapNow2[$id] ?? 0) !== ($mapBefore2[$id] ?? 0)) {
        $fail("unlinked event {$id} must not change when the venue is edited");
    }
}
$expected = $afterDmitry;
foreach ($expected as &$item) {
    if (($item['venue']['sourceId'] ?? null) === (string) $moscow['ID']) {
        $item['venue']['address'] = 'Москва, ул. Лесная, 7к1';
    }
}
unset($item);
$expectContent($expected, $afterVenue);

// 3. Editorial change on the demo event itself (kept by the repeat-seed check).
$editElement((int) $demo['ID'], ['fields' => ['NAME' => 'Фронтенд-митап (изменён)'], 'properties' => ['CAPACITY' => 120]]);
$afterEdit = $repository->export();
$byId3 = $exportById($afterEdit);
if ('Фронтенд-митап (изменён)' !== ($byId3[$demoId]['translations']['ru']['title'] ?? null) || 120 !== ($byId3[$demoId]['capacity'] ?? null)) {
    $fail('the demo event must reflect the editorial change');
}
$expected = $afterVenue;
foreach ($expected as &$item) {
    if ($item['sourceId'] === $demoId) {
        $item['translations']['ru']['title'] = 'Фронтенд-митап (изменён)';
        $item['capacity'] = 120;
    }
}
unset($item);
$expectContent($expected, $afterEdit);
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

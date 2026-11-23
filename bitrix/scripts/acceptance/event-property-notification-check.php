<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: changing the
 * exported CAPACITY property of an existing event in Bitrix (via
 * CIBlockElement::SetPropertyValuesEx, no CIBlockElement::Update) registers
 * exactly one stable notification in b_eventhub_content_outbox with SOURCE_ID
 * equal to the string form of the event element ID, and a call with an invalid
 * event ID (0) leaves the queue intact. The temporary CAPACITY change is made
 * on the eventhub-demo fixture inside a database transaction that is rolled
 * back so the stand data is left untouched.
 */

use Bitrix\Main\Application;
use Bitrix\Main\Loader;

if (!Loader::includeModule('iblock')) {
    throw new RuntimeException('iblock module is not installed');
}

$failures = [];
$fail = static function (string $message) use (&$failures): void {
    $failures[] = $message;
    echo 'FAIL: '.$message."\n";
};

/**
 * Read a snapshot of the outbox table as [ID => SOURCE_ID]. If the table does
 * not exist the snapshot is empty.
 */
$outboxSnapshot = static function (): array {
    $connection = Application::getConnection();
    if (!$connection->isTableExists('b_eventhub_content_outbox')) {
        return [];
    }
    $result = $connection->query(
        'SELECT ID, SOURCE_ID FROM b_eventhub_content_outbox ORDER BY ID',
    );
    $map = [];
    while ($row = $result->fetch()) {
        $map[(int) $row['ID']] = (string) $row['SOURCE_ID'];
    }

    return $map;
};

$blockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch()['ID'];
if ($blockId === 0) {
    throw new RuntimeException('eventhub-events infoblock is missing');
}

$demoRow = CIBlockElement::GetList(['ID' => 'ASC'], [
    'IBLOCK_ID' => $blockId,
    'XML_ID' => 'eventhub-demo',
], false)->Fetch();
if (!$demoRow) {
    throw new RuntimeException('eventhub-demo fixture is missing in eventhub-events');
}
$eventId = (int) $demoRow['ID'];

/**
 * Read the current CAPACITY value of the demo event through the CMS API.
 */
$readCapacity = static function () use ($eventId, $blockId): int {
    $result = CIBlockElement::GetProperty($blockId, $eventId, 'sort', 'asc', ['CODE' => 'CAPACITY']);
    $property = $result->Fetch();
    if (!$property) {
        throw new RuntimeException('CAPACITY property is missing on the demo event');
    }

    return (int) $property['VALUE'];
};

$originalCapacity = $readCapacity();
$newCapacity = $originalCapacity + 1;

$connection = Application::getConnection();
$snapshotBefore = $outboxSnapshot();

$connection->startTransaction();
try {
    // 1. Changing CAPACITY registers exactly one notification.
    CIBlockElement::SetPropertyValuesEx($eventId, $blockId, ['CAPACITY' => $newCapacity]);
    $savedCapacity = $readCapacity();
    if ($savedCapacity !== $newCapacity) {
        $fail("CMS must save the new CAPACITY {$newCapacity}, got {$savedCapacity}");
    }

    $snapshotAfterChange = $outboxSnapshot();
    $addedIds = array_diff_key($snapshotAfterChange, $snapshotBefore);
    if (count($addedIds) !== 1) {
        $fail('exactly one outbox row must appear after a CAPACITY change, got '.count($addedIds));
    }
    foreach ($addedIds as $sourceId) {
        if ((string) $eventId !== $sourceId) {
            $fail('the new outbox row SOURCE_ID must be "'.(string) $eventId.'", got "'.$sourceId.'"');
        }
    }
    $altered = 0;
    foreach ($snapshotBefore as $outboxId => $sourceId) {
        if (($snapshotAfterChange[$outboxId] ?? null) !== $sourceId) {
            $altered++;
        }
    }
    if ($altered !== 0) {
        $fail('existing outbox rows must not disappear or change, got '.$altered.' altered');
    }

    // 2. A call with an invalid event ID (0) leaves the queue intact.
    $snapshotBeforeInvalid = $outboxSnapshot();
    CIBlockElement::SetPropertyValuesEx(0, $blockId, ['CAPACITY' => $newCapacity]);
    $snapshotAfterInvalid = $outboxSnapshot();
    if ($snapshotAfterInvalid !== $snapshotBeforeInvalid) {
        $fail('a call with invalid event ID 0 must keep the outbox queue intact');
    }
} finally {
    $connection->rollbackTransaction();
}

if ($failures !== []) {
    echo 'Event-property notification checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Event-property notification checks passed (event={$eventId}, capacity {$originalCapacity} -> {$newCapacity})\n";

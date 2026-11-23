<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: a successful
 * CIBlockElement::Add() on the eventhub-events infoblock registers exactly one
 * stable notification in b_eventhub_content_outbox with SOURCE_ID equal to the
 * string form of the returned CMS element ID, and a rejected Add (missing
 * required NAME) leaves the queue intact. Runs inside a database transaction
 * that is rolled back so the stand is left without the temporary event or its
 * row.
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

// Same structure as the demo event in bitrix/scripts/seed.php, but on an
// independent temporary element so the stand data is never touched.
$enumValue = static function (string $code, string $xmlId) use ($blockId): int {
    $propertyId = (int) CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch()['ID'];
    if ($propertyId === 0) {
        throw new RuntimeException('Missing property '.$code);
    }
    $row = CIBlockPropertyEnum::GetList([], ['IBLOCK_PROPERTY_ID' => $propertyId, 'XML_ID' => $xmlId])->Fetch();
    if (!$row) {
        throw new RuntimeException("Missing enum value {$xmlId} for {$code}");
    }

    return (int) $row['ID'];
};

$createFields = [
    'IBLOCK_ID' => $blockId,
    'XML_ID' => 'eventhub-acceptance-create-'.bin2hex(random_bytes(4)),
    'ACTIVE' => 'Y',
    'NAME' => 'Acceptance create-check event',
    'DETAIL_TEXT' => 'Временное мероприятие для проверки уведомления о создании.',
    'DETAIL_TEXT_TYPE' => 'text',
    'PROPERTY_VALUES' => [
        'STARTS_AT' => '2027-03-15T18:00:00+03:00',
        'TIMEZONE' => 'Europe/Moscow',
        'CAPACITY' => 50,
        'FORMAT' => $enumValue('FORMAT', 'offline'),
        'CITY_CODE' => $enumValue('CITY_CODE', 'moscow'),
        'TOPIC_CODE' => $enumValue('TOPIC_CODE', 'frontend'),
    ],
];

$connection = Application::getConnection();
$snapshotBefore = $outboxSnapshot();
$createdId = 0;

$connection->startTransaction();
try {
    // 1. A successful Add registers exactly one notification.
    $element = new CIBlockElement();
    $id = $element->Add($createFields);
    if (!$id) {
        throw new RuntimeException('Cannot create temporary event: '.implode('; ', $element->getErrorsAsArray()));
    }
    $createdId = (int) $id;
    $snapshotAfterSuccess = $outboxSnapshot();

    $addedIds = array_diff_key($snapshotAfterSuccess, $snapshotBefore);
    if (count($addedIds) !== 1) {
        $fail('exactly one outbox row must appear after a successful Add, got '.count($addedIds));
    }
    foreach ($addedIds as $sourceId) {
        if ((string) $createdId !== $sourceId) {
            $fail('the new outbox row SOURCE_ID must be "'.(string) $createdId.'", got "'.$sourceId.'"');
        }
    }
    $altered = 0;
    foreach ($snapshotBefore as $outboxId => $sourceId) {
        if (($snapshotAfterSuccess[$outboxId] ?? null) !== $sourceId) {
            $altered++;
        }
    }
    if ($altered !== 0) {
        $fail('existing outbox rows must not disappear or change, got '.$altered.' altered');
    }

    // 2. A rejected Add (missing required NAME) leaves the queue intact.
    $rejectedFields = $createFields;
    unset($rejectedFields['NAME']);
    $rejected = new CIBlockElement();
    if ($rejected->Add($rejectedFields)) {
        $fail('rejected Add without required NAME must return false');
    }
    $snapshotAfterReject = $outboxSnapshot();
    if ($snapshotAfterReject !== $snapshotAfterSuccess) {
        $fail('rejected Add must keep the outbox queue intact');
    }
} finally {
    $connection->rollbackTransaction();
}

if ($failures !== []) {
    echo 'Event-create notification checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Event-create notification checks passed (event={$createdId})\n";

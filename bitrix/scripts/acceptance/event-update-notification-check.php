<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: a successful edit of
 * an existing event registers exactly one stable notification in
 * b_eventhub_content_outbox with SOURCE_ID equal to the element ID, and a
 * rejected CMS edit leaves the queue intact.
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

// Deterministic fixture: the seeded demo event.
$blockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch()['ID'];
if ($blockId === 0) {
    throw new RuntimeException('eventhub-events infoblock is missing');
}
$row = CIBlockElement::GetList(
    [],
    ['IBLOCK_ID' => $blockId, '=XML_ID' => 'eventhub-demo'],
    false,
    false,
    ['ID', 'NAME'],
)->Fetch();
if (!$row) {
    throw new RuntimeException('Seed element eventhub-demo is missing');
}

$eventId = (int) $row['ID'];
$originalName = (string) $row['NAME'];
$snapshotBefore = $outboxSnapshot();

try {
    // 1. A successful edit of the event registers exactly one notification.
    $element = new CIBlockElement();
    if (!$element->Update($eventId, ['NAME' => $originalName.' (notification-check)'])) {
        $fail('successful edit must return true, got: '.implode('; ', $element->getErrorsAsArray()));
    }
    $snapshotAfterSuccess = $outboxSnapshot();

    $addedIds = array_diff_key($snapshotAfterSuccess, $snapshotBefore);
    if (count($addedIds) !== 1) {
        $fail('exactly one outbox row must appear after a successful edit, got '.count($addedIds));
    }
    foreach ($addedIds as $id => $sourceId) {
        if ((string) $eventId !== $sourceId) {
            $fail('the new outbox row SOURCE_ID must be "'.(string) $eventId.'", got "'.$sourceId.'"');
        }
    }
    $altered = 0;
    foreach ($snapshotBefore as $id => $sourceId) {
        if (($snapshotAfterSuccess[$id] ?? null) !== $sourceId) {
            $altered++;
        }
    }
    if ($altered !== 0) {
        $fail('existing outbox rows must not disappear or change, got '.$altered.' altered');
    }

    // 2. A rejected edit (empty required NAME) leaves the queue intact.
    $element2 = new CIBlockElement();
    if ($element2->Update($eventId, ['NAME' => ''])) {
        $fail('rejected edit with empty NAME must return false');
    }
    $snapshotAfterReject = $outboxSnapshot();
    if ($snapshotAfterReject !== $snapshotAfterSuccess) {
        $fail('rejected edit must keep the outbox queue intact');
    }
} finally {
    // Restore the demo event name; a failed restore fails the test.
    $element3 = new CIBlockElement();
    if (!$element3->Update($eventId, ['NAME' => $originalName])) {
        $fail('could not restore the demo event name: '.implode('; ', $element3->getErrorsAsArray()));
    }
}

if ($failures !== []) {
    echo 'Event-update notification checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Event-update notification checks passed (event={$eventId})\n";

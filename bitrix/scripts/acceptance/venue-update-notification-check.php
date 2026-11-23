<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: a successful,
 * standalone rename of a shared venue in Bitrix (via CIBlockElement::Update,
 * no event re-save) registers exactly one stable notification per related
 * event in b_eventhub_content_outbox with SOURCE_ID equal to the string form
 * of each related event element ID, an unrelated event is skipped, and a
 * rejected venue update (empty NAME) leaves the queue intact. The temporary
 * Moscow -> Design Sprint link is made inside a database transaction that is
 * rolled back so the stand data is left untouched.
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

$findElementId = static function (int $blockId, string $xmlId): int {
    $row = CIBlockElement::GetList(['ID' => 'ASC'], [
        'IBLOCK_ID' => $blockId,
        'XML_ID' => $xmlId,
    ], false)->Fetch();
    if (!$row) {
        throw new RuntimeException($xmlId.' fixture is missing');
    }

    return (int) $row['ID'];
};

$eventsBlockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch()['ID'];
if ($eventsBlockId === 0) {
    throw new RuntimeException('eventhub-events infoblock is missing');
}
$venuesBlockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-venues'])->Fetch()['ID'];
if ($venuesBlockId === 0) {
    throw new RuntimeException('eventhub-venues infoblock is missing');
}

$moscowId = $findElementId($venuesBlockId, 'eventhub-venue-moscow');
$demoId = $findElementId($eventsBlockId, 'eventhub-demo');
$paidId = $findElementId($eventsBlockId, 'eventhub-paid');
$unpublishedId = $findElementId($eventsBlockId, 'eventhub-unpublished');

/**
 * Read the related VENUE element ID of an event through the CMS API.
 */
$readVenueId = static function (int $eventId) use ($eventsBlockId): string {
    $row = CIBlockElement::GetProperty($eventsBlockId, $eventId, 'sort', 'asc', ['CODE' => 'VENUE'])->Fetch();

    return $row ? (string) ($row['VALUE'] ?? '') : '';
};

$connection = Application::getConnection();
$connection->startTransaction();
try {
    // Fixture: link the Moscow venue to the unpublished Design Sprint so that
    // two related events (Frontend Meetup and Design Sprint) exist.
    CIBlockElement::SetPropertyValuesEx($unpublishedId, $eventsBlockId, [
        'VENUE' => $moscowId,
    ]);
    $linkedVenueId = $readVenueId($unpublishedId);
    if ($linkedVenueId !== (string) $moscowId) {
        throw new RuntimeException('Moscow venue was not linked to the unpublished event, VENUE='.$linkedVenueId);
    }

    // Initial snapshot after fixtures.
    $snapshotBefore = $outboxSnapshot();

    // 1. A successful standalone venue rename registers exactly one
    // notification per related event, including the unpublished one, and
    // skips the unrelated paid event.
    $venue = new CIBlockElement();
    if (!$venue->Update($moscowId, ['NAME' => 'Тестовая правка'])) {
        $fail('CIBlockElement::Update must return true for a valid venue rename: '.implode('; ', $venue->getErrorsAsArray()));
    }

    $snapshotAfterUpdate = $outboxSnapshot();
    $addedRows = array_diff_key($snapshotAfterUpdate, $snapshotBefore);
    if (count($addedRows) !== 2) {
        $fail('exactly two outbox rows must appear after a venue rename, got '.count($addedRows));
    }
    // Exact set comparison of the related event element IDs.
    if (count($addedRows) === 2) {
        $expectedSources = [(string) $demoId, (string) $unpublishedId];
        $actualSources = array_values($addedRows);
        sort($expectedSources);
        sort($actualSources);
        if ($actualSources !== $expectedSources) {
            $fail('the new outbox rows SOURCE_ID must be "'.implode('", "', $expectedSources).'", got "'.implode('", "', $actualSources).'"');
        }
        if (in_array((string) $paidId, $actualSources, true)) {
            $fail('the unrelated paid event '.$paidId.' must not be notified after a venue rename');
        }
    }
    $altered = 0;
    foreach ($snapshotBefore as $outboxId => $sourceId) {
        if (($snapshotAfterUpdate[$outboxId] ?? null) !== $sourceId) {
            $altered++;
        }
    }
    if ($altered !== 0) {
        $fail('existing outbox rows must not disappear or change, got '.$altered.' altered');
    }

    // 2. A rejected venue update (empty NAME) leaves the queue intact.
    $snapshotBeforeInvalid = $outboxSnapshot();
    $rejectedVenue = new CIBlockElement();
    if ($rejectedVenue->Update($moscowId, ['NAME' => ''])) {
        $fail('rejected update with empty NAME must return false');
    }
    $snapshotAfterInvalid = $outboxSnapshot();
    if ($snapshotAfterInvalid !== $snapshotBeforeInvalid) {
        $fail('a rejected venue update must keep the outbox queue intact');
    }
} finally {
    $connection->rollbackTransaction();
}

if ($failures !== []) {
    echo 'Venue-update notification checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Venue-update notification checks passed (venue={$moscowId}, related events {$demoId},{$unpublishedId}, skipped {$paidId})\n";

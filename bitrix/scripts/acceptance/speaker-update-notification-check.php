<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: a successful,
 * standalone rename of a shared speaker in Bitrix (via CIBlockElement::Update,
 * no event re-save) registers exactly one stable notification per related
 * event in b_eventhub_content_outbox with SOURCE_ID equal to the string form
 * of each related event element ID, and a rejected speaker update (empty NAME)
 * leaves the queue intact. The temporary Dmitry -> Design Sprint link is made
 * inside a database transaction that is rolled back so the stand data is left
 * untouched.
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
$speakersBlockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-speakers'])->Fetch()['ID'];
if ($speakersBlockId === 0) {
    throw new RuntimeException('eventhub-speakers infoblock is missing');
}

$annaId = $findElementId($speakersBlockId, 'eventhub-speaker-anna');
$dmitryId = $findElementId($speakersBlockId, 'eventhub-speaker-dmitry');
$backendId = $findElementId($eventsBlockId, 'eventhub-paid');
$unpublishedId = $findElementId($eventsBlockId, 'eventhub-unpublished');

/**
 * Read the related SPEAKERS element IDs of an event through the CMS API.
 * The property API returns one row per stored value, so no splitting is
 * needed.
 */
$readSpeakerIds = static function (int $eventId) use ($eventsBlockId): array {
    $result = CIBlockElement::GetProperty($eventsBlockId, $eventId, 'sort', 'asc', ['CODE' => 'SPEAKERS']);
    $values = [];
    while ($row = $result->Fetch()) {
        if ((string) $row['VALUE'] !== '') {
            $values[] = (string) $row['VALUE'];
        }
    }
    if ($values === []) {
        throw new RuntimeException('SPEAKERS property is missing on the event');
    }

    return $values;
};

$connection = Application::getConnection();
$connection->startTransaction();
try {
    // Fixture: link Dmitry to the unpublished Design Sprint so that two
    // related events (Backend Conference and Design Sprint) exist.
    CIBlockElement::SetPropertyValuesEx($unpublishedId, $eventsBlockId, [
        'SPEAKERS' => [$annaId, $dmitryId],
    ]);
    $linkedIds = $readSpeakerIds($unpublishedId);
    if (!in_array((string) $dmitryId, $linkedIds, true)) {
        throw new RuntimeException('Dmitry was not linked to the unpublished event');
    }

    // Initial snapshot after fixtures.
    $snapshotBefore = $outboxSnapshot();

    // 1. A successful standalone speaker rename registers exactly one
    // notification per related event.
    $speaker = new CIBlockElement();
    if (!$speaker->Update($dmitryId, ['NAME' => 'Дмитрий Орловский'])) {
        $fail('CIBlockElement::Update must return true for a valid speaker rename: '.implode('; ', $speaker->getErrorsAsArray()));
    }

    $snapshotAfterUpdate = $outboxSnapshot();
    $addedIds = array_diff_key($snapshotAfterUpdate, $snapshotBefore);
    if (count($addedIds) !== 2) {
        $fail('exactly two outbox rows must appear after a speaker rename, got '.count($addedIds));
    }
    // Exact set comparison of the related event element IDs.
    if (count($addedIds) === 2) {
        $expectedSources = [(string) $backendId, (string) $unpublishedId];
        $actualSources = array_values($addedIds);
        sort($expectedSources);
        sort($actualSources);
        if ($actualSources !== $expectedSources) {
            $fail('the new outbox rows SOURCE_ID must be "'.implode('", "', $expectedSources).'", got "'.implode('", "', $actualSources).'"');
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

    // 2. A rejected speaker update (empty NAME) leaves the queue intact.
    $snapshotBeforeInvalid = $outboxSnapshot();
    $rejectedSpeaker = new CIBlockElement();
    if ($rejectedSpeaker->Update($dmitryId, ['NAME' => ''])) {
        $fail('rejected update with empty NAME must return false');
    }
    $snapshotAfterInvalid = $outboxSnapshot();
    if ($snapshotAfterInvalid !== $snapshotBeforeInvalid) {
        $fail('a rejected speaker update must keep the outbox queue intact');
    }
} finally {
    $connection->rollbackTransaction();
}

if ($failures !== []) {
    echo 'Speaker-update notification checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Speaker-update notification checks passed (speaker={$dmitryId}, related events {$backendId},{$unpublishedId})\n";

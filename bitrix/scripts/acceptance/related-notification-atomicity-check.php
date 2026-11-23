<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: a standalone rename
 * of a shared speaker (CIBlockElement::Update) fans out one notification per
 * related event to b_eventhub_content_outbox. When a row of that fan-out is
 * rejected, the queue must be left exactly as it was before the fan-out and
 * the write error must be visible to the caller.
 *
 * The rejection is injected without touching production code: a TEMPORARY
 * table with the outbox name shadows the real table for this PHP process only
 * and carries a named CHECK constraint that forbids the SOURCE_ID of one
 * related event. Only a write error that names this constraint counts as the
 * expected rejection, so an unrelated failure (a TypeError, a missing method)
 * cannot pass for it. The temporary Dmitry -> Design Sprint link and the
 * speaker rename both happen inside a database transaction that is rolled
 * back, so the stand data is left untouched.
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
 * Read a full snapshot of the outbox table as [ID => SOURCE_ID].
 */
$outboxSnapshot = static function (): array {
    $connection = Application::getConnection();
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

$dmitryId = $findElementId($speakersBlockId, 'eventhub-speaker-dmitry');
$annaId = $findElementId($speakersBlockId, 'eventhub-speaker-anna');
$backendId = $findElementId($eventsBlockId, 'eventhub-paid');
$designSprintId = $findElementId($eventsBlockId, 'eventhub-unpublished');

$connection = Application::getConnection();
$temporaryTableName = 'b_eventhub_content_outbox';
$temporaryTableCreated = false;
$connection->startTransaction();
try {
    // Fixture: Dmitry is seeded on Backend Conference; link him to Design
    // Sprint as well so the rename has two related events to fan out to.
    CIBlockElement::SetPropertyValuesEx($designSprintId, $eventsBlockId, [
        'SPEAKERS' => [$annaId, $dmitryId],
    ]);
    $linkedIds = [];
    $propertyResult = CIBlockElement::GetProperty(
        $eventsBlockId,
        $designSprintId,
        'sort',
        'asc',
        ['CODE' => 'SPEAKERS'],
    );
    while ($row = $propertyResult->Fetch()) {
        if ((string) $row['VALUE'] !== '') {
            $linkedIds[] = (string) $row['VALUE'];
        }
    }
    if (!in_array((string) $dmitryId, $linkedIds, true)) {
        throw new RuntimeException('Dmitry was not linked to the Design Sprint fixture');
    }
    if ($backendId === $designSprintId) {
        throw new RuntimeException('the two related event fixtures share one element ID');
    }

    // The fan-out writes the related event IDs; одна строка отклонена - the
    // named CHECK constraint rejects the larger element ID on the queue table
    // itself.
    $rejectConstraint = 'outbox_atomicity_reject_source';
    $allowedId = min($backendId, $designSprintId);
    $rejectedId = max($backendId, $designSprintId);

    $connection->query(sprintf(
        'CREATE TEMPORARY TABLE %s (ID INT NOT NULL AUTO_INCREMENT PRIMARY KEY, SOURCE_ID VARCHAR(255) NOT NULL, CONSTRAINT %s CHECK (SOURCE_ID <> \'%d\')) ENGINE=InnoDB',
        $temporaryTableName,
        $rejectConstraint,
        $rejectedId,
    ));
    $temporaryTableCreated = true;

    // A pre-existing queue row that no part of the fan-out is allowed to touch.
    $connection->query(sprintf(
        'INSERT INTO %s (SOURCE_ID) VALUES (\'%s\')',
        $temporaryTableName,
        '424242',
    ));
    $snapshotBefore = $outboxSnapshot();
    if (array_values($snapshotBefore) !== ['424242']) {
        throw new RuntimeException('the temporary outbox table was not prepared: '.json_encode($snapshotBefore));
    }

    $writeError = '';
    $speaker = new CIBlockElement();
    try {
        $updated = $speaker->Update($dmitryId, ['NAME' => 'Атомарная тестовая правка']);
        if ($updated !== true) {
            $writeError = implode('; ', $speaker->getErrorsAsArray());
        }
    } catch (Throwable $error) {
        $writeError = $error->getMessage();
    }
    if ($writeError !== '') {
        echo 'Write error reported by Update: '.$writeError."\n";
    }
    // A write error counts only when it names the injected constraint: any
    // other Throwable or CMS error is not the expected DB rejection.
    $writeErrorVisible = $writeError !== '' && str_contains($writeError, $rejectConstraint);

    $snapshotAfter = $outboxSnapshot();

    if (!$writeErrorVisible) {
        $fail('a failed outbox write must be reported to the caller, not swallowed');
    }
    if ($snapshotAfter !== $snapshotBefore) {
        $fail('a failed fan-out must keep the queue intact');
    }
    echo 'queue before: '.json_encode($snapshotBefore)."\n";
    echo 'queue after:  '.json_encode($snapshotAfter)."\n";
    echo "related events: first={$allowedId}, rejected={$rejectedId}\n";
} finally {
    $connection->rollbackTransaction();
    if ($temporaryTableCreated) {
        $connection->query('DROP TEMPORARY TABLE IF EXISTS '.$temporaryTableName);
    }
}

if ($failures !== []) {
    echo 'Related-notification atomicity checks failed: '.count($failures)."\n";
    exit(1);
}
echo 'Related-notification atomicity checks passed'."\n";

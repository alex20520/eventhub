<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';

/**
 * Acceptance check for task 5.1 of verify-event-delivery: a standalone
 * property edit of a shared content element (the missing EN biography of the
 * Dmitry speaker and the address of the Moscow venue), made through
 * CIBlockElement::SetPropertyValuesEx without resaving any event, registers
 * exactly one notification in b_eventhub_content_outbox per event that
 * actually uses that content element (the paid Backend Conference for Dmitry,
 * the demo Frontend Meetup for Moscow) and none for the other events. A call
 * with an invalid element ID (0) leaves the queue intact. Both temporary
 * property edits run inside their own database transaction that is rolled
 * back, so the stand data is left untouched.
 *
 * The shared relations of the three seed events are forced into a known state
 * inside each transaction before the initial snapshot, because the stand may
 * carry extra editorial links (for example a second Dmitry relation on the
 * unpublished event) that would make one shared-content edit notify an event
 * this check does not expect. Only the paid event is linked to Dmitry, the
 * demo and unpublished events only to Anna, only the demo event holds the
 * Moscow venue, the paid event holds Vladivostok and the unpublished event has
 * no venue at all.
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
 * Read a snapshot of the outbox table as [ID => SOURCE_ID], keeping the value
 * as returned by the database so its type can be asserted. If the table does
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
        $map[(int) $row['ID']] = $row['SOURCE_ID'];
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

/**
 * Reassemble long-text chunks, including their technical storage positions.
 * Other string properties retain their ordinary CMS representation.
 */
$readProperty = static function (int $blockId, int $elementId, string $code): string {
    $result = CIBlockElement::GetProperty($blockId, $elementId, 'sort', 'asc', ['CODE' => $code]);
    $rows = [];
    while ($row = $result->Fetch()) {
        if ($row['USER_TYPE'] !== 'EventHubLongText') {
            return (string) ($row['VALUE'] ?? '');
        }
        if ($row['PROPERTY_VALUE_ID']) {
            $rows[] = ['VALUE' => $row['VALUE'], 'DESCRIPTION' => $row['DESCRIPTION']];
        }
    }

    return \EventHub\Content\ContentTexts::fromStorage($rows) ?? '';
};

/**
 * Read the stored element IDs of a multiple-value relation property through
 * the CMS API. The property API returns one row per stored value, so no
 * splitting is needed and an empty list means the property has no value.
 */
$readRelationIds = static function (int $blockId, int $elementId, string $code): array {
    $result = CIBlockElement::GetProperty($blockId, $elementId, 'sort', 'asc', ['CODE' => $code]);
    $ids = [];
    while ($row = $result->Fetch()) {
        $id = (int) ($row['VALUE'] ?? 0);
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    return $ids;
};

$eventsBlockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch()['ID'];
if ($eventsBlockId === 0) {
    throw new RuntimeException('eventhub-events infoblock is missing');
}
$speakersBlockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-speakers'])->Fetch()['ID'];
if ($speakersBlockId === 0) {
    throw new RuntimeException('eventhub-speakers infoblock is missing');
}
$venuesBlockId = (int) CIBlock::GetList([], ['XML_ID' => 'eventhub-venues'])->Fetch()['ID'];
if ($venuesBlockId === 0) {
    throw new RuntimeException('eventhub-venues infoblock is missing');
}

$demoId = $findElementId($eventsBlockId, 'eventhub-demo');
$paidId = $findElementId($eventsBlockId, 'eventhub-paid');
$unpublishedId = $findElementId($eventsBlockId, 'eventhub-unpublished');
$annaId = $findElementId($speakersBlockId, 'eventhub-speaker-anna');
$dmitryId = $findElementId($speakersBlockId, 'eventhub-speaker-dmitry');
$moscowId = $findElementId($venuesBlockId, 'eventhub-venue-moscow');
$vladivostokId = $findElementId($venuesBlockId, 'eventhub-venue-vladivostok');

/**
 * Force the shared relations of the three seed events into a controlled state
 * and prove the target links through the CMS API: the paid event is the only
 * one linked to Dmitry, the demo and unpublished events only to Anna, the demo
 * event holds the Moscow venue, the paid event Vladivostok, and the
 * unpublished event no venue at all. Called inside the scenario transaction
 * before the initial snapshot, so the writes are rolled back with it.
 */
$isolateRelations = static function () use (
    $fail,
    $eventsBlockId,
    $readRelationIds,
    $demoId,
    $paidId,
    $unpublishedId,
    $annaId,
    $dmitryId,
    $moscowId,
    $vladivostokId,
): void {
    $speakerLists = [
        $demoId => [$annaId],
        $paidId => [$dmitryId, $annaId],
        $unpublishedId => [$annaId],
    ];
    foreach ($speakerLists as $eventId => $speakerIds) {
        CIBlockElement::SetPropertyValuesEx($eventId, $eventsBlockId, ['SPEAKERS' => $speakerIds]);
    }

    $venueValues = [
        $demoId => $moscowId,
        $paidId => $vladivostokId,
        $unpublishedId => false,
    ];
    foreach ($venueValues as $eventId => $venueId) {
        CIBlockElement::SetPropertyValuesEx($eventId, $eventsBlockId, ['VENUE' => $venueId]);
    }

    if (!in_array($dmitryId, $readRelationIds($eventsBlockId, $paidId, 'SPEAKERS'), true)) {
        $fail('fixture: the paid event must be linked to the Dmitry speaker');
    }
    foreach ([$demoId, $unpublishedId] as $eventId) {
        $speakerIds = $readRelationIds($eventsBlockId, $eventId, 'SPEAKERS');
        if ($speakerIds !== [$annaId]) {
            $fail('fixture: event '.$eventId.' must be linked to the Anna speaker only, got ['.implode(', ', $speakerIds).']');
        }
    }
    $expectedVenues = [
        $demoId => $moscowId,
        $paidId => $vladivostokId,
        $unpublishedId => 0,
    ];
    foreach ($expectedVenues as $eventId => $venueId) {
        $venueIds = $readRelationIds($eventsBlockId, $eventId, 'VENUE');
        if ($venueIds !== ($venueId === 0 ? [] : [$venueId])) {
            $fail('fixture: event '.$eventId.' must be linked to the venue '.($venueId === 0 ? 'none' : $venueId).', got ['.implode(', ', $venueIds).']');
        }
    }
};

/**
 * Run one standalone related-property edit inside its own transaction and
 * assert the resulting queue state: the controlled relations really landed,
 * the property is really stored, exactly one notification appears with the
 * expected event ID as a string SOURCE_ID, the event that used to be polluted
 * stays unnotified, previous rows survive, and an invalid element ID (0) keeps
 * the queue intact.
 */
$runScenario = static function (
    string $label,
    int $blockId,
    int $elementId,
    string $code,
    string $newValue,
    int $expectedEventId,
    int $forbiddenEventId,
) use ($fail, $outboxSnapshot, $readProperty, $isolateRelations): void {
    $connection = Application::getConnection();
    $connection->startTransaction();
    try {
        $isolateRelations();
        $snapshotBefore = $outboxSnapshot();

        CIBlockElement::SetPropertyValuesEx($elementId, $blockId, [$code => $newValue]);

        $savedValue = $readProperty($blockId, $elementId, $code);
        if ($savedValue !== $newValue) {
            $fail($label.': the CMS must store the new '.$code.' "'.$newValue.'", got "'.$savedValue.'"');
        }

        $snapshotAfter = $outboxSnapshot();
        $addedRows = array_diff_key($snapshotAfter, $snapshotBefore);
        if (count($addedRows) !== 1) {
            $fail($label.': exactly one outbox row must appear after a standalone '.$code.' change, got '.count($addedRows));
        }
        foreach ($addedRows as $outboxId => $sourceId) {
            if (!is_string($sourceId)) {
                $fail($label.': the new outbox row '.$outboxId.' SOURCE_ID must be a string, got '.gettype($sourceId));
            }
            if ((string) $sourceId !== (string) $expectedEventId) {
                $fail($label.': the new outbox row SOURCE_ID must be "'.$expectedEventId.'", got "'.$sourceId.'"');
            }
            if ((string) $sourceId === (string) $forbiddenEventId) {
                $fail($label.': the unrelated event '.$forbiddenEventId.' must not be notified after a standalone '.$code.' change');
            }
        }
        $altered = 0;
        foreach ($snapshotBefore as $outboxId => $sourceId) {
            if (($snapshotAfter[$outboxId] ?? null) !== $sourceId) {
                $altered++;
            }
        }
        if ($altered !== 0) {
            $fail($label.': existing outbox rows must not disappear or change, got '.$altered.' altered');
        }

        // An invalid element ID (0) must not enqueue anything.
        $snapshotBeforeInvalid = $outboxSnapshot();
        CIBlockElement::SetPropertyValuesEx(0, $blockId, [$code => $newValue]);
        $snapshotAfterInvalid = $outboxSnapshot();
        if ($snapshotAfterInvalid !== $snapshotBeforeInvalid) {
            $fail($label.': a call with invalid element ID 0 must keep the outbox queue intact');
        }
    } finally {
        $connection->rollbackTransaction();
    }
};

// 1. The first EN translation of the Dmitry biography is used only by the
// paid Backend Conference, so only that event is notified.
$runScenario(
    'speaker BIO_EN',
    $speakersBlockId,
    $dmitryId,
    'BIO_EN',
    'Backend architect focused on distributed systems and PostgreSQL in production.',
    $paidId,
    $unpublishedId,
);

// 2. The Moscow venue is used only by the demo Frontend Meetup, so only that
// event is notified.
$runScenario(
    'venue ADDRESS',
    $venuesBlockId,
    $moscowId,
    'ADDRESS',
    'Москва, ул. Зелёная, 21',
    $demoId,
    $unpublishedId,
);

if ($failures !== []) {
    echo 'Related-property notification checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Related-property notification checks passed (speaker={$dmitryId} -> event={$paidId}, venue={$moscowId} -> event={$demoId})\n";

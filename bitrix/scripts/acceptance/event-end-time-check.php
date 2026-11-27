<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';
require __DIR__.'/AdminFormClient.php';

use Bitrix\Main\Application;
use EventHub\Content\EventRepository;

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, (string) $exception."\n");
    exit(1);
});

$block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
$blockId = (int) $block['ID'];
$event = CIBlockElement::GetList([], ['IBLOCK_ID' => $blockId, '=XML_ID' => 'eventhub-demo'])->Fetch();
$id = (int) $event['ID'];
$property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => 'ENDS_AT'])->Fetch();
$startProperty = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => 'STARTS_AT'])->Fetch();
if (!$property || !$startProperty) {
    throw new RuntimeException('Apply migrations before timing acceptance');
}
$propertyId = (int) $property['ID'];
$client = new AdminFormClient($blockId);
$connection = Application::getConnection();
$export = static fn (): array => (new EventRepository())->export((string) $id)[0];
$queue = static fn (): array => $connection->query("SELECT ID FROM b_eventhub_content_outbox WHERE SOURCE_ID='{$id}' ORDER BY ID")->fetchAll();
$initial = $export();
$originalFields = $client->fields($id);
$checks = 0;
$expect = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$submit = static function (mixed $value, ?int $target = null) use ($client, $id, $propertyId): string {
    $target ??= $propertyId;
    $fields = array_values(array_filter($client->fields($id), static fn (array $field): bool => !str_starts_with($field[0], "PROP[{$target}][")));
    $fields[] = ["PROP[{$target}][n0]", $value];

    return $client->submit($id, $fields);
};
try {
    $end = (new DateTimeImmutable($initial['endsAt'] ?? $initial['startsAt']))->modify('+4 hours')->format(DateTimeInterface::RFC3339);
    $beforeQueue = $queue();
    $submit($end);
    $saved = $export();
    $expect($saved['endsAt'] === $end, 'End time was not saved through the real form');
    $expect($saved['sourceVersion'] > $initial['sourceVersion'], 'End-only edit did not change source version');
    $expect(count($queue()) > count($beforeQueue), 'End-only edit did not notify delivery');
    $unchanged = static function (array $snapshot): array {
        unset($snapshot['endsAt'], $snapshot['sourceVersion']);

        return $snapshot;
    };
    $expect($unchanged($initial) === $unchanged($saved), 'End-only form changed unrelated content');
    foreach ([
        $initial['startsAt'],
        (new DateTimeImmutable($initial['startsAt']))->modify('-1 second')->format(DateTimeInterface::RFC3339),
        '2026-02-30T22:00:00+03:00', '2026-12-18T22:00:00',
        '2026-12-18T22:00:00.01Z', '2026-12-18T22:00:00+24:00',
        '2026-12-18T22:00:00+03:60', '0000-12-18T22:00:00Z',
    ] as $invalid) {
        $beforeQueue = $queue();
        $page = $submit($invalid);
        $expect(str_contains($page, 'ENDS_AT'), 'Invalid end lacks a field diagnostic');
        $expect($export() === $saved, 'Invalid end changed the stored event');
        $expect($queue() === $beforeQueue, 'Invalid end emitted a success notification');
    }
    $beforeQueue = $queue();
    $page = $submit($end, (int) $startProperty['ID']);
    $expect(str_contains($page, 'ENDS_AT'), 'Changing only the start bypassed interval validation');
    $expect($export() === $saved, 'Invalid start changed the stored event');
    $expect($queue() === $beforeQueue, 'Invalid start emitted a success notification');
    $beforeQueue = $queue();
    $submit('');
    $cleared = $export();
    $expect($cleared['endsAt'] === null, 'Cleared end was not exported as null');
    $expect($cleared['sourceVersion'] > $saved['sourceVersion'], 'Clearing end did not revise the snapshot');
    $expect(count($queue()) > count($beforeQueue), 'Clearing end did not notify delivery');
    $expect($unchanged($initial) === $unchanged($cleared), 'Clearing end changed start or programme');
} finally {
    $client->submit($id, $originalFields);
    $expect($export()['endsAt'] === $initial['endsAt'], 'Original end was not restored');
}
echo "PASS: {$checks} real event timing form checks (event={$id}, original restored)\n";

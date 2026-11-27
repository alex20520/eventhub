<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';
require __DIR__.'/AdminFormClient.php';

set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, (string) $exception."\n");
    exit(1);
});

use Bitrix\Main\Application;
use EventHub\Content\ProgrammeItems;
use EventHub\Content\EventRepository;

$block = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
if (!$block) {
    throw new RuntimeException('Missing events infoblock');
}
$blockId = (int) $block['ID'];
$event = CIBlockElement::GetList(['ID' => 'ASC'], ['IBLOCK_ID' => $blockId, 'XML_ID' => 'eventhub-demo'], false)->Fetch();
$property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => 'PROGRAMME_ITEMS'])->Fetch();
if (!$event || !$property) {
    throw new RuntimeException('Apply migrations and seed before acceptance');
}
$id = (int) $event['ID'];
$propertyId = (int) $property['ID'];
$connection = Application::getConnection();
$read = static function () use ($connection, $id, $propertyId): ?array {
    $rows = $connection->query("SELECT VALUE, DESCRIPTION FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID={$id} AND IBLOCK_PROPERTY_ID={$propertyId} ORDER BY ID")->fetchAll();

    return ProgrammeItems::fromStorage($rows);
};
$queue = static function () use ($connection, $id): array {
    $rows = $connection->query("SELECT ID, SOURCE_ID FROM b_eventhub_content_outbox WHERE SOURCE_ID='{$id}' ORDER BY ID");
    $result = [];
    while ($row = $rows->fetch()) {
        $result[] = $row;
    }

    return $result;
};
$checks = 0;
$expect = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$client = new AdminFormClient($blockId);
$initial = $read();
$otherContent = static function () use ($connection, $id): array {
    $element = $connection->query("SELECT NAME, CODE, XML_ID, ACTIVE, SORT, PREVIEW_TEXT, PREVIEW_TEXT_TYPE, DETAIL_TEXT, DETAIL_TEXT_TYPE FROM b_iblock_element WHERE ID={$id}")->fetch();
    $snapshot = (new EventRepository())->export((string) $id)[0];
    unset($snapshot['programmeItems'], $snapshot['sourceVersion']);
    $properties = [];
    $rows = $connection->query(
        "SELECT p.CODE, ep.VALUE, ep.VALUE_ENUM, ep.DESCRIPTION FROM b_iblock_element_property ep"
        ." JOIN b_iblock_property p ON p.ID=ep.IBLOCK_PROPERTY_ID"
        ." WHERE ep.IBLOCK_ELEMENT_ID={$id} AND p.CODE IN ('PROGRAM_RU', 'PROGRAM_EN')"
        .' ORDER BY p.CODE, ep.ID',
    );
    while ($row = $rows->fetch()) {
        $properties[] = $row;
    }

    // Native form saves normalize empty property metadata; compare source
    // content plus the hidden legacy rows, not incidental row representation.
    return [$element, $snapshot, $properties];
};
$initialOtherContent = $otherContent();
$export = static fn (): array => (new EventRepository())->export((string) $id)[0];
$submit = static function (array $value) use ($client, $id, $propertyId, $otherContent, $initialOtherContent, $expect): string {
    $fields = $client->fields($id);
    $fields = array_values(array_filter($fields, static fn (array $field): bool => !str_starts_with($field[0], "PROP[{$propertyId}][")));
    $pairs = [];
    $flatten = static function (string $name, mixed $value) use (&$flatten, &$pairs): void {
        if (is_array($value)) {
            foreach ($value as $key => $nested) {
                $flatten($name.'['.$key.']', $nested);
            }
        } else {
            $pairs[] = [$name, (string) $value];
        }
    };
    $flatten("PROP[{$propertyId}][n0][VALUE]", $value);

    $page = $client->submit($id, array_merge($fields, $pairs));
    $after = $otherContent();
    if ($after !== $initialOtherContent) {
        fwrite(STDERR, json_encode(['expected' => $initialOtherContent, 'actual' => $after], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
    }
    $expect($after === $initialOtherContent, 'Programme form changed unrelated event fields');

    return $page;
};
$row = static fn (string $title): array => [
    'id' => '', 'startsAt' => '2026-12-18T19:00:00+03:00',
    'ru' => ['title' => $title, 'description' => 'Описание <буквально>', 'descriptionInherit' => '0'],
    'en' => ['title' => '', 'titleInherit' => '0', 'description' => '', 'descriptionInherit' => '1'],
];
$editor = static function (?array $items): array {
    if ($items === null) {
        return ['state' => 'null'];
    }
    $rows = [];
    foreach ($items as $item) {
        $row = [
            'id' => $item['id'], 'startsAt' => $item['startsAt'],
            'enPresent' => array_key_exists('en', $item['translations']) ? '1' : '0',
        ];
        foreach (['ru', 'en'] as $locale) {
            foreach (['title', 'description'] as $field) {
                $text = $item['translations'][$locale][$field] ?? null;
                $row[$locale][$field] = $text ?? '';
                if ($locale === 'en' || $field === 'description') {
                    $row[$locale][$field.'Inherit'] = $text === null ? '1' : '0';
                }
            }
        }
        $rows[] = $row;
    }

    return ['state' => 'items', 'items' => $rows];
};
try {
    $page = $client->page($id);
    $expect(str_contains($page, 'data-programme-editor'), 'Real form lacks the programme editor');
    $expect(str_contains($client->request('/local/js/eventhub/programme-editor.js'), 'data-programme-add'), 'Editor JS is not accessible');
    $xpath = AdminFormClient::document($page);
    foreach (['PROGRAM_RU', 'PROGRAM_EN'] as $code) {
        $legacy = CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch();
        $expect($xpath->query('//*[self::input or self::textarea or self::select][starts-with(@name, "PROP['.$legacy['ID'].']")]')->length === 0, 'Legacy programme still has editable controls: '.$code);
    }
    $submit(['state' => 'items', 'items' => [$row('Первый'), $row('Второй')]]);
    $saved = $read();
    $expect(count($saved ?? []) === 2, 'Two programme rows were not saved through HTTP');
    $ids = array_column($saved, 'id');
    $expect($ids[0] !== $ids[1] && strlen($ids[0]) === 32, 'CMS did not generate distinct IDs');
    $expect($saved[0]['translations']['en'] === ['title' => '', 'description' => null], 'Independent EN empty/fallback lost');
    $snapshot = $export();
    $expect($snapshot['programmeItems'] === $saved, 'Export lost the raw programme translations');
    $expect($export() === $snapshot, 'Unchanged export bumped the version');
    $form = $editor($saved);
    $form['items'][0]['ru']['description'] = 'Изменено только описание';
    $beforeQueue = $queue();
    $submit($form);
    $expect($read()[0]['translations']['ru']['description'] === 'Изменено только описание', 'Description edit lost');
    $changed = $export();
    $expect($changed['sourceVersion'] > $snapshot['sourceVersion'], 'Description-only edit did not revise the snapshot');
    $expect(count($queue()) > count($beforeQueue), 'Description edit did not notify delivery');
    $snapshot = $changed;
    $form['items'] = array_reverse($form['items'], true);
    $beforeQueue = $queue();
    $submit($form);
    $expect(array_column($read(), 'id') === array_reverse($ids), 'Reordering changed IDs or sorted rows');
    $changed = $export();
    $expect($changed['sourceVersion'] > $snapshot['sourceVersion'], 'Reordering did not revise the snapshot');
    $expect(count($queue()) > count($beforeQueue), 'Reordering did not notify delivery');
    $snapshot = $changed;
    array_pop($form['items']);
    $beforeQueue = $queue();
    $submit($form);
    $expect(array_column($read(), 'id') === [$ids[1]], 'Removing a row failed');
    $changed = $export();
    $expect($changed['sourceVersion'] > $snapshot['sourceVersion'], 'Removal did not revise the snapshot');
    $expect(count($queue()) > count($beforeQueue), 'Removal did not notify delivery');
    $valid = $form;
    $invalid = [];
    $bad = $valid;
    $bad['items'][] = reset($bad['items']);
    $invalid['duplicate ID'] = $bad;
    foreach ([
        'blank title' => ['ru', 'title', " \t"],
        'long title' => ['ru', 'title', str_repeat('я', 256)],
        'long description' => ['en', 'description', str_repeat('я', 501)],
        'bad date' => [null, 'startsAt', '2026-02-30T19:00:00+03:00'],
        'no offset' => [null, 'startsAt', '2026-12-18T19:00:00'],
        'wrong type' => ['ru', 'title', ['bad']],
    ] as $label => [$locale, $field, $text]) {
        $bad = $valid;
        $key = array_key_first($bad['items']);
        if ($locale === null) {
            $bad['items'][$key][$field] = $text;
        } else {
            $bad['items'][$key][$locale][$field] = $text;
            $bad['items'][$key][$locale][$field.'Inherit'] = '0';
        }
        $invalid[$label] = $bad;
    }
    $invalid['too many rows'] = ['state' => 'items', 'items' => array_fill(0, 101, $row('Доклад'))];
    $invalid['truncated PHP form'] = $valid + ['editorVersion' => '1', 'count' => (string) count($valid['items'])];
    $invalid['missing submitted row'] = $valid + ['editorVersion' => '1', 'count' => '100', 'complete' => '1'];
    foreach ($invalid as $label => $bad) {
        $before = $read();
        $beforeQueue = $queue();
        $page = $submit($bad);
        $expect(str_contains($page, 'PROGRAMME_ITEMS'), 'Missing error: '.$label);
        $expect(str_contains($page, 'data-programme-editor'), 'Error removed editor controls: '.$label);
        $expect($read() === $before, 'Invalid form changed stored programme: '.$label);
        $expect($queue() === $beforeQueue, 'Invalid form emitted success notification: '.$label);
    }
    $submit(['state' => 'items']);
    $expect($read() === [], 'Explicit empty list lost');
    $expect($export()['programmeItems'] === [], 'Empty list lost in export');
    $submit(['state' => 'null']);
    $expect($read() === null, 'Null programme lost');
    $expect($export()['programmeItems'] === null, 'Null programme lost in export');

    $maximum = [];
    for ($i = 0; $i < 100; ++$i) {
        $maximum[] = [
            'id' => str_pad((string) $i, 100, 'x'),
            'startsAt' => '2026-12-18T19:00:00+03:00',
            'translations' => [
                'ru' => ['title' => str_repeat("\u{1F600}", 255), 'description' => str_repeat("\u{1F600}", 500)],
                'en' => ['title' => str_repeat('я', 255), 'description' => str_repeat('я', 500)],
            ],
        ];
    }
    $expect(strlen(ProgrammeItems::encode($maximum)) > 300000, 'Maximum fixture does not exercise TEXT overflow');
    $submit($editor($maximum));
    $expect($read() === $maximum, 'Maximum legal programme was truncated in the CMS database');
    $expect($export()['programmeItems'] === $maximum, 'Maximum legal programme was truncated in export');
    $context = stream_context_create(['http' => [
        'header' => 'X-Integration-Secret: '.getenv('BITRIX_API_SECRET'),
        'timeout' => 30,
    ]]);
    $http = json_decode(file_get_contents('http://127.0.0.1/local/api/events.php?id='.$id, false, $context), true, 512, JSON_THROW_ON_ERROR);
    $expect(($http['schemaVersion'] ?? null) === 2, 'Programme export changed the source envelope version');
    $expect(($http['items'][0]['programmeItems'] ?? null) === $maximum, 'Protected HTTP export lost the maximum programme');
    $expect(AdminFormClient::document($client->page($id))->query('//fieldset[@data-programme-row][not(ancestor::template)]')->length === 100, 'Maximum programme cannot be reopened');

    $storedRow = $connection->query(
        "SELECT ID, VALUE FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID={$id} AND IBLOCK_PROPERTY_ID={$propertyId} ORDER BY ID LIMIT 1",
    )->fetch();
    $storedRowId = (int) $storedRow['ID'];
    try {
        $connection->query("UPDATE b_iblock_element_property SET VALUE='{' WHERE ID={$storedRowId}");
        try {
            $export();
            throw new RuntimeException('Corrupt stored JSON was exported as an empty programme');
        } catch (UnexpectedValueException $exception) {
            $expect(str_contains($exception->getMessage(), 'Event '.$id.': PROGRAMME_ITEMS: invalid JSON'), 'Corrupt programme diagnostic must identify the event and field');
        }
        $beforeQueue = $queue();
        $page = $client->submit($id, $client->fields($id));
        $expect(str_contains($page, 'PROGRAMME_ITEMS'), 'Corrupt programme must block an unrelated form save');
        $expect($queue() === $beforeQueue, 'Corrupt programme form emitted a success notification');
        $expect($connection->query("SELECT VALUE FROM b_iblock_element_property WHERE ID={$storedRowId}")->fetch()['VALUE'] === '{', 'Corrupt programme was silently cleared by an unrelated form save');
    } finally {
        $originalValue = $connection->getSqlHelper()->forSql((string) $storedRow['VALUE']);
        $connection->query("UPDATE b_iblock_element_property SET VALUE='{$originalValue}' WHERE ID={$storedRowId}");
    }
    $expect($otherContent() === $initialOtherContent, 'Corrupt programme form changed unrelated event content');
    $connection->query(
        "DELETE FROM b_iblock_element_property WHERE IBLOCK_ELEMENT_ID={$id} AND IBLOCK_PROPERTY_ID={$propertyId}",
    );
    $expect($export()['programmeItems'] === null, 'Missing CMS property must export as null');
} finally {
    $submit($editor($initial));
    $expect($read() === $initial, 'Original programme was not restored');
}
echo "PASS: {$checks} real programme form checks (event={$id}, original restored)\n";

<?php

declare(strict_types=1);

require dirname(__DIR__).'/local/modules/eventhub/lib/Content/ProgrammeItems.php';
require dirname(__DIR__).'/local/modules/eventhub/lib/Property/ProgrammeItemsProperty.php';

use EventHub\Content\ProgrammeItems;
use EventHub\Property\ProgrammeItemsProperty;

$checks = 0;
$expect = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $call, string $message) use ($expect): void {
    try {
        $call();
    } catch (UnexpectedValueException $exception) {
        $expect(str_contains($exception->getMessage(), 'PROGRAMME_ITEMS'), 'Missing field diagnostic: '.$message);

        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
};
$item = [
    'id' => 'first',
    'startsAt' => '2026-12-18T19:00:00+03:00',
    'translations' => [
        'ru' => ['title' => 'Доклад', 'description' => 'Описание'],
        'en' => ['title' => '', 'description' => null],
    ],
];
$expect(ProgrammeItems::decode(null) === null, 'Missing property must remain null');
$expect(ProgrammeItems::decode('') === null, 'Unset property must remain null');
$expect(ProgrammeItems::decode('null') === null, 'JSON null must remain null');
$expect(ProgrammeItems::decode('[]') === [], 'Explicitly cleared list must remain []');
$expect(ProgrammeItems::decode(ProgrammeItems::encode([$item])) === [$item], 'Translation states must round-trip');
$emptyEnglish = $item;
$emptyEnglish['translations']['en'] = new stdClass();
$normalized = ProgrammeItems::decode(json_encode([$emptyEnglish], JSON_THROW_ON_ERROR));
$expect($normalized[0]['translations']['en'] === ['title' => null, 'description' => null], 'An empty EN object must inherit both fields');
foreach ([[], ['not an object']] as $invalidEnglish) {
    $invalid = $item;
    $invalid['translations']['en'] = $invalidEnglish;
    $reject(static fn () => ProgrammeItems::decode(json_encode([$invalid], JSON_THROW_ON_ERROR)), 'An EN list is not an object');
}
$expect(ProgrammeItems::validate([$item, array_replace($item, ['id' => 'second'])])[1]['id'] === 'second', 'Editorial order must be preserved');

foreach (['{}', '"text"', 'true', '[', '0', '[null]'] as $document) {
    $reject(static fn () => ProgrammeItems::decode($document), $document);
}
foreach ([false, 5, 'text', ['id' => $item]] as $document) {
    $reject(static fn () => ProgrammeItems::validate($document), 'not a list');
}
$reject(static fn () => ProgrammeItems::validate([$item, $item]), 'duplicate ID');
$reject(static fn () => ProgrammeItems::validate(array_fill(0, 101, $item)), 'too many items');
$hundred = [];
for ($i = 0; $i < 100; ++$i) {
    $hundred[] = array_replace($item, ['id' => 'item-'.$i]);
}
$expect(count(ProgrammeItems::validate($hundred)) === 100, '100 items must be accepted');
$boundary = $item;
$boundary['id'] = str_repeat('я', 100);
$boundary['translations']['ru']['title'] = str_repeat('я', 255);
$boundary['translations']['ru']['description'] = str_repeat('я', 500);
$boundary['translations']['en']['title'] = str_repeat('я', 255);
$boundary['translations']['en']['description'] = str_repeat('я', 500);
$expect(ProgrammeItems::validate([$boundary]) === [$boundary], 'Limits must count Unicode code points');
foreach ([
    ['id' => ''],
    ['id' => str_repeat('я', 101)],
    ['id' => true],
    ['startsAt' => false],
    ['translations' => null],
    ['translations' => []],
    ['translations' => ['ru' => []]],
    ['translations' => ['ru' => ['title' => null]]],
    ['translations' => ['ru' => ['title' => "\t\n "]]],
    ['translations' => ['ru' => ['title' => "\u{00A0}"]]],
    ['translations' => ['ru' => ['title' => str_repeat('я', 256)]]],
    ['translations' => ['ru' => ['title' => 'Title', 'description' => str_repeat('я', 501)]]],
    ['translations' => ['ru' => ['title' => 'Title', 'description' => 1]]],
    ['translations' => ['ru' => ['title' => 'Title'], 'en' => null]],
    ['translations' => ['ru' => ['title' => 'Title'], 'en' => ['title' => false]]],
] as $override) {
    $reject(static fn () => ProgrammeItems::validate([array_replace($item, $override)]), 'invalid item field');
}
foreach ([
    '2026-02-30T18:00:00+03:00',
    '2026-02-29T18:00:00+03:00',
    '2026-12-18T24:00:00+03:00',
    '2026-12-18T19:00:60Z',
    '2026-12-18T19:00:00',
    '2026-12-18 19:00:00+03:00',
    '2026-12-18T19:00:00.001Z',
    '2026-12-18T19:00:00+24:00',
    '2026-12-18T19:00:00+03:60',
    '0000-12-18T19:00:00Z',
    '10000-12-18T19:00:00Z',
    "2026-12-18T19:00:00Z\n",
] as $date) {
    $reject(static fn () => ProgrammeItems::validate([array_replace($item, ['startsAt' => $date])]), 'invalid date '.$date);
}
foreach (['0001-01-01T00:00:00Z', '9999-12-31T23:59:59-12:00', '2028-02-29T12:30:00+14:00'] as $date) {
    $expect(ProgrammeItems::validDateTime($date), 'Valid boundary date rejected: '.$date);
}

$form = [
    'state' => 'items',
    'items' => [
        8 => [
            'id' => '', 'startsAt' => $item['startsAt'],
            'ru' => ['title' => 'Title', 'description' => '', 'descriptionInherit' => '0'],
            'en' => ['title' => '', 'titleInherit' => '0', 'description' => '', 'descriptionInherit' => '1'],
        ],
    ],
];
$saved = ProgrammeItemsProperty::convertToDb([], ['VALUE' => $form]);
$parsed = ProgrammeItems::decode($saved['VALUE']);
$expect(strlen($parsed[0]['id']) === 32, 'CMS must assign an ID to a new row');
$expect($parsed[0]['translations']['en'] === ['title' => '', 'description' => null], 'EN choices must be independent');
$expect($parsed[0]['translations']['ru']['description'] === '', 'Empty RU description must survive');
$expect(ProgrammeItemsProperty::convertToDb([], $saved) === $saved, 'Saved IDs and JSON must remain stable');
$absentEnglish = $form;
$absentEnglish['items'][8]['enPresent'] = '0';
$absentEnglish['items'][8]['en']['titleInherit'] = '1';
$expect(!array_key_exists('en', ProgrammeItemsProperty::read($absentEnglish)[0]['translations']), 'Saving an absent EN object must not introduce a source change');
$absentEnglish['items'][8]['en']['titleInherit'] = '0';
$expect(ProgrammeItemsProperty::read($absentEnglish)[0]['translations']['en']['title'] === '', 'A new explicit EN value must override an absent object');
$absentEnglish['items'][8]['enPresent'] = '1';
$absentEnglish['items'][8]['en']['titleInherit'] = '1';
$expect(ProgrammeItemsProperty::read($absentEnglish)[0]['translations']['en'] === ['title' => null, 'description' => null], 'An existing nullable EN object must remain present');
$form['items'][8]['id'] = $parsed[0]['id'];
$form['items'][3] = array_replace($form['items'][8], ['id' => 'second']);
$form['items'] = array_reverse($form['items'], true);
$reordered = ProgrammeItemsProperty::read($form);
$expect(array_column($reordered, 'id') === ['second', $parsed[0]['id']], 'Form order must not be sorted by row key');
$form['items'][8]['ru']['title'] = '';
$expect(ProgrammeItemsProperty::checkFields([], ['VALUE' => $form]) !== [], 'CheckFields must reject before saving');
$reject(static fn () => ProgrammeItemsProperty::convertToDb([], ['VALUE' => $form]), 'Invalid values cannot be persisted directly');
$expect(ProgrammeItemsProperty::read(['state' => 'items']) === [], 'Deleting all rows must retain []');
$expect(ProgrammeItemsProperty::read(['state' => 'null']) === null, 'Unset state must retain null');
$reject(static fn () => ProgrammeItemsProperty::read(['state' => false]), 'Invalid editor state');
$complete = [
    'state' => 'items', 'editorVersion' => '1', 'count' => '0', 'complete' => '1',
];
$expect(ProgrammeItemsProperty::read($complete) === [], 'Complete browser form must be accepted');
$truncated = $complete;
unset($truncated['complete']);
$reject(static fn () => ProgrammeItemsProperty::read($truncated), 'A PHP-truncated browser form must not replace the programme');
$truncated = array_replace($complete, ['count' => '100']);
$reject(static fn () => ProgrammeItemsProperty::read($truncated), 'Missing rows must not replace the programme');

$expect(ProgrammeItems::fromStorage([]) === null, 'Absent property must remain null');
foreach ([null, [], [$item], [$item, array_replace($item, ['id' => 'second'])]] as $items) {
    $expect(ProgrammeItems::fromStorage(ProgrammeItems::storageValues($items)) === $items, 'Native multiple property must round-trip');
}
$reject(static fn () => ProgrammeItems::fromStorage([['VALUE' => 'null'], ['VALUE' => ProgrammeItems::encode([$item])]]), 'Mixed null and items');
$reject(static fn () => ProgrammeItems::fromStorage([['VALUE' => '[]'], ['VALUE' => ProgrammeItems::encode([$item])]]), 'Mixed empty and items');
$reject(static fn () => ProgrammeItems::fromStorage([['VALUE' => ProgrammeItems::encode([$item])], ['VALUE' => ProgrammeItems::encode([$item])]]), 'Duplicate IDs across property values');
$maximum = [];
for ($i = 0; $i < 100; ++$i) {
    $maximum[] = array_replace($boundary, ['id' => str_pad((string) $i, 100, 'x')]);
}
$values = ProgrammeItems::storageValues($maximum);
$expect(strlen(ProgrammeItems::encode($maximum)) > 300000, 'Boundary document must exceed a single TEXT value');
$expect(count($values) === 100, 'Every item must have its own storage value');
$expect(max(array_map(static fn (array $value): int => strlen($value['VALUE']), $values)) < 65535, 'Each storage value must fit TEXT');
$expect(ProgrammeItems::fromStorage($values) === $maximum, 'Maximum Unicode programme must round-trip');
$expect(ProgrammeItems::fromStorage(array_reverse($values)) === $maximum, 'Storage positions must restore order independently of row IDs');
$badPositions = $values;
$badPositions[1]['DESCRIPTION'] = '0';
$reject(static fn () => ProgrammeItems::fromStorage($badPositions), 'Duplicate position');
$badPositions[1]['DESCRIPTION'] = '';
$reject(static fn () => ProgrammeItems::fromStorage($badPositions), 'Missing position');
$badPositions[1]['DESCRIPTION'] = '100';
$reject(static fn () => ProgrammeItems::fromStorage($badPositions), 'Invalid position');
$reject(static fn () => ProgrammeItemsProperty::convertToDb([], ['VALUE' => ProgrammeItems::encode($maximum)]), 'Oversized direct storage must never truncate');

echo 'PASS: '.$checks." programme data and editor conversion checks\n";

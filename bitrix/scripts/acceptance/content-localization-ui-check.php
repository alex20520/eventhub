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

$connection = Application::getConnection();
$checks = 0;
$expect = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$contexts = [];
foreach (['eventhub-events' => 'eventhub-demo', 'eventhub-speakers' => 'eventhub-speaker-anna', 'eventhub-venues' => 'eventhub-venue-moscow'] as $xmlId => $elementXmlId) {
    $block = CIBlock::GetList([], ['XML_ID' => $xmlId])->Fetch();
    $element = CIBlockElement::GetList([], ['IBLOCK_ID' => $block['ID'], '=XML_ID' => $elementXmlId])->Fetch();
    $client = new AdminFormClient((int) $block['ID']);
    $id = (int) $element['ID'];
    $contexts[$xmlId] = [$client, $id, $client->fields($id)];
}
$eventId = $contexts['eventhub-events'][1];
$export = static fn (): array => (new EventRepository())->export((string) $eventId)[0];
$initial = $export();
$queue = static fn (): array => $connection->query('SELECT ID, SOURCE_ID FROM b_eventhub_content_outbox ORDER BY ID')->fetchAll();

try {
    foreach ([
        'eventhub-events' => ['TITLE_EN' => ['translations', 'en', 'title'], 'PREVIEW_TEXT_EN' => ['translations', 'en', 'description'], 'DESCRIPTION_EN' => ['translations', 'en', 'body']],
        'eventhub-speakers' => ['NAME_EN' => ['speakers', 0, 'nameEn'], 'BIO_EN' => ['speakers', 0, 'bioEn']],
        'eventhub-venues' => ['NAME_EN' => ['venue', 'nameEn'], 'ADDRESS_EN' => ['venue', 'addressEn']],
    ] as $xmlId => $properties) {
        [$client, $id] = $contexts[$xmlId];
        foreach ($properties as $code => $path) {
            foreach ([['N', 'Собственный текст <literal>'], ['N', ''], ['Y', 'Stored but inherited']] as [$mode, $value]) {
                $before = $export();
                $allBefore = (new EventRepository())->export();
                $beforeQueue = $queue();
                $client->submit($id, $client->withProperties($id, [$code => $value, $code.'_INHERIT' => $mode]));
                $after = $export();
                $actual = $after;
                foreach ($path as $key) {
                    $actual = $actual[$key];
                }
                $expect($actual === ($mode === 'Y' ? null : $value), $xmlId.' '.$code.': own/empty/null lost');
                $expect($after['sourceVersion'] > $before['sourceVersion'], $code.': edit did not change version');
                $expect(count($queue()) > count($beforeQueue), $code.': edit did not notify delivery');
                $expect($after['programmeItems'] === $initial['programmeItems'], $code.': programme changed');
                if ($xmlId !== 'eventhub-events') {
                    $allAfter = array_column((new EventRepository())->export(), null, 'sourceId');
                    $newNotifications = array_slice($queue(), count($beforeQueue));
                    foreach ($allBefore as $snapshot) {
                        $linked = $xmlId === 'eventhub-speakers'
                            ? in_array((string) $id, array_column($snapshot['speakers'], 'sourceId'), true)
                            : ($snapshot['venue']['sourceId'] ?? null) === (string) $id;
                        if ($linked) {
                            $expect($allAfter[$snapshot['sourceId']]['sourceVersion'] > $snapshot['sourceVersion'], $code.': linked event version did not change');
                            $expect(in_array($snapshot['sourceId'], array_map('strval', array_column($newNotifications, 'SOURCE_ID')), true), $code.': linked event was not notified');
                        }
                    }
                }
            }
            $client->submit($id, $client->withProperties($id, [$code.'_INHERIT' => 'N']));
            $before = $export();
            $beforeQueue = $queue();
            $limit = EventHub\Content\ContentTexts::limit($code);
            foreach ([str_repeat('я', $limit + 1), ['invalid']] as $bad) {
                $page = $client->submit($id, $client->withProperties($id, [$code => $bad]));
                $expect(str_contains($page, $code), $code.': no validation diagnostic');
                $expect($export() === $before, $code.': invalid text changed the snapshot');
                $expect($queue() === $beforeQueue, $code.': invalid text emitted success notification');
            }
        }
    }
    // Exercise the actual TEXT byte limit with 65,535 four-byte code points.
    foreach (['eventhub-events' => 'DESCRIPTION_EN', 'eventhub-speakers' => 'BIO_EN'] as $xmlId => $code) {
        [$client, $id] = $contexts[$xmlId];
        $maximum = str_repeat("\u{1F600}", 65535);
        $client->submit($id, $client->withProperties($id, [$code => $maximum, $code.'_INHERIT' => 'N']));
        $saved = $export();
        $actual = $xmlId === 'eventhub-events' ? $saved['translations']['en']['body'] : $saved['speakers'][0]['bioEn'];
        $expect($actual === $maximum, $code.': maximum legal Unicode text was truncated');
        $xpath = AdminFormClient::document($client->page($id));
        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => CIBlockElement::GetIBlockByID($id), 'CODE' => $code])->Fetch();
        $reopened = $xpath->evaluate('string(//textarea[starts-with(@name, "PROP['.$property['ID'].']")])');
        $expect($reopened === $maximum, $code.': maximum text cannot be reopened');
    }
    [$client, $id] = $contexts['eventhub-events'];
    $fields = $client->fields($id);
    foreach ($fields as &$field) {
        if ($field[0] === 'PREVIEW_TEXT') {
            $field[1] = 'Independent short RU';
        }
        if ($field[0] === 'DETAIL_TEXT') {
            $field[1] = 'Independent full RU';
        }
    }
    unset($field);
    $client->submit($id, $fields);
    $saved = $export();
    $expect($saved['translations']['ru']['description'] === 'Independent short RU', 'RU summary did not come from PREVIEW_TEXT');
    $expect($saved['translations']['ru']['body'] === 'Independent full RU', 'RU body did not come from DETAIL_TEXT');
    foreach (['PREVIEW_TEXT' => 500, 'DETAIL_TEXT' => 65535, 'NAME' => 255] as $fieldName => $limit) {
        $fields = $client->fields($id);
        foreach ($fields as &$field) {
            if ($field[0] === $fieldName) {
                $field[1] = str_repeat('я', $limit + 1);
            }
        }
        unset($field);
        $beforeQueue = $queue();
        $page = $client->submit($id, $fields);
        $expect(str_contains($page, $fieldName), $fieldName.': missing RU validation error');
        $expect($export() === $saved, $fieldName.': invalid RU text changed the snapshot');
        $expect($queue() === $beforeQueue, $fieldName.': invalid RU text emitted success notification');
    }
} finally {
    foreach (array_reverse($contexts) as [$client, $id, $fields]) {
        $client->submit($id, $fields);
    }
    $restored = $export();
    unset($initial['sourceVersion'], $restored['sourceVersion']);
    foreach (['speakers', 'venue'] as $related) {
        if ($related === 'speakers') {
            foreach ($initial[$related] as &$speaker) {
                unset($speaker['sourceVersion']);
            }
            unset($speaker);
            foreach ($restored[$related] as &$speaker) {
                unset($speaker['sourceVersion']);
            }
            unset($speaker);
        } elseif ($initial[$related] !== null) {
            unset($initial[$related]['sourceVersion'], $restored[$related]['sourceVersion']);
        }
    }
    $expect($initial === $restored, 'Original CMS content was not restored');
}
echo "PASS: {$checks} real text/localization form checks (originals restored)\n";

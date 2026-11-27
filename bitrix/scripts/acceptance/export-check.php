<?php

declare(strict_types=1);

/**
 * Acceptance checks for the protected Bitrix export of the relational event
 * content change. Uses the CMS only to resolve stable fixture XML_IDs; the
 * snapshots are fetched over protected HTTP. Modes "initial" save a snapshot,
 * "stable" checks byte-identical re-exports, "compare" checks that a repeat
 * seed kept the editorial changes.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI-only');
}

require dirname(__DIR__).'/bootstrap.php';

$mode = $argv[1] ?? 'initial';
$url = 'http://localhost/local/api/events.php';
$secret = getenv('BITRIX_API_SECRET') ?: '';
$failures = [];

$fetch = static function (bool $withSecret) use ($url, $secret): array {
    $headers = ['Accept: application/json'];
    if ($withSecret) {
        $headers[] = 'X-Integration-Secret: '.$secret;
    }
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'header' => implode("\r\n", $headers),
        'ignore_errors' => true,
        'timeout' => 30,
    ]]);
    $body = file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        }
    }

    return [$status, (string) $body];
};

$fail = static function (string $message) use (&$failures): void {
    $failures[] = $message;
    echo 'FAIL: '.$message."\n";
};

[$unauthorizedStatus] = $fetch(false);
if (200 !== $unauthorizedStatus) {
    echo "PASS: export without secret rejected (HTTP {$unauthorizedStatus})\n";
} else {
    $fail('export without secret must not return 200');
}

[$status, $body] = $fetch(true);
if (200 !== $status) {
    $fail("export with secret returned HTTP {$status}: ".substr($body, 0, 200));
    exit(1);
}

$document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
if (2 !== ($document['schemaVersion'] ?? null) || !is_array($document['items']) || [] === $document['items']) {
    $fail('export envelope must be schemaVersion 2 with a non-empty items list');
    exit(1);
}

$byId = [];
foreach ($document['items'] as $item) {
    foreach (['sourceId', 'sourceVersion', 'published', 'startsAt', 'timezone', 'capacity', 'format', 'cityCode', 'topicCode', 'translations', 'venue', 'speakers', 'programmeItems'] as $key) {
        if (!array_key_exists($key, $item)) {
            $fail("item {$item['sourceId']} misses key {$key}");
        }
    }
    if (!is_int($item['sourceVersion'] ?? null) || ($item['sourceVersion'] ?? 0) < 1) {
        $fail("item {$item['sourceId']} has no positive integer sourceVersion");
    }
    if (!preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', (string) ($item['startsAt'] ?? ''))) {
        $fail("item {$item['sourceId']} startsAt lacks an explicit offset");
    }
    if (!in_array($item['timezone'] ?? '', \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
        $fail("item {$item['sourceId']} has an unknown IANA timezone");
    }
    $byId[$item['sourceId']] = $item;
}

$eventsBlock = CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
if (!$eventsBlock) {
    throw new RuntimeException('eventhub-events fixture block is missing');
}
$expectEvent = static function (string $xmlId, array $checks) use ($eventsBlock, $byId, $fail): void {
    $element = CIBlockElement::GetList([], [
        'IBLOCK_ID' => (int) $eventsBlock['ID'], '=XML_ID' => $xmlId,
    ], false, false, ['ID'])->Fetch();
    $item = $element ? ($byId[(string) $element['ID']] ?? null) : null;
    if ($item === null) {
        $fail('expected event "'.$xmlId.'" is missing from the export');

        return;
    }
    foreach ($checks as $label => $predicate) {
        if (!$predicate($item)) {
            $fail("event \"{$xmlId}\": {$label}");
        }
    }
};

$expectEvent('eventhub-demo', [
    'published' => static fn (array $i): bool => true === $i['published'],
    'venue in Moscow timezone' => static fn (array $i): bool => null !== $i['venue'] && 'Europe/Moscow' === $i['venue']['timezone'],
    'one speaker at position 0' => static fn (array $i): bool => 1 === count($i['speakers']) && 0 === $i['speakers'][0]['position'],
    'speaker has own version' => static fn (array $i): bool => is_int($i['speakers'][0]['sourceVersion'] ?? null),
    'own EN title and summary, missing EN body' => static fn (array $i): bool => 'Frontend Meetup' === $i['translations']['en']['title']
        && 'Practical accessibility and frontend development.' === $i['translations']['en']['description']
        && null === $i['translations']['en']['body'],
    'partial programme translation stays raw' => static fn (array $i): bool => 'Registration' === ($i['programmeItems'][0]['translations']['en']['title'] ?? null)
        && null === $i['programmeItems'][0]['translations']['en']['description'],
]);

$expectEvent('eventhub-paid', [
    'price in minor units' => static fn (array $i): bool => 250000 === $i['priceAmountMinor'] && 'RUB' === $i['priceCurrency'],
    'registration opens earlier' => static fn (array $i): bool => null !== $i['registrationOpensAt'],
    'two speakers ordered' => static fn (array $i): bool => 2 === count($i['speakers']) && [0, 1] === array_column($i['speakers'], 'position'),
    'venue in Vladivostok timezone' => static fn (array $i): bool => null !== $i['venue'] && 'Asia/Vladivostok' === $i['venue']['timezone'],
    'full EN body preserved' => static fn (array $i): bool => null !== $i['translations']['en']['body'],
]);

$expectEvent('eventhub-unpublished', [
    'explicitly unpublished' => static fn (array $i): bool => false === $i['published'],
    'no venue link' => static fn (array $i): bool => null === $i['venue'],
]);

switch ($mode) {
    case 'initial':
        file_put_contents('/tmp/ecr-export-snapshot.json', $body);
        break;
    case 'stable':
        [, $again] = $fetch(true);
        if ($body === $again) {
            echo "PASS: repeated export is byte-identical (versions stable)\n";
        } else {
            $fail('repeated export differs: versions must be stable for unchanged content');
        }
        break;
    case 'compare':
        $previous = file_get_contents('/tmp/ecr-export-snapshot.json');
        if (false === $previous) {
            $fail('no previous export snapshot to compare');

            break;
        }
        $before = json_decode($previous, true, 512, JSON_THROW_ON_ERROR);
        if (count($before['items']) !== count($document['items'])) {
            $fail('repeat seed changed the number of exported events');
        }
        foreach ($before['items'] as $old) {
            $new = $byId[$old['sourceId']] ?? null;
            if (null === $new) {
                $fail('repeat seed dropped event '.$old['sourceId']);

                continue;
            }
            foreach ($old as $key => $value) {
                if (!array_key_exists($key, $new) || $value !== $new[$key]) {
                    $fail('repeat seed changed field '.$key.' of event '.$old['sourceId']);
                }
            }
        }
        break;
    default:
        fwrite(STDERR, "Unknown mode {$mode}\n");
        exit(2);
}

if ($failures !== []) {
    echo 'Export checks failed: '.count($failures)."\n";
    exit(1);
}
echo "Export checks passed (mode={$mode}, events=".count($document['items']).")\n";

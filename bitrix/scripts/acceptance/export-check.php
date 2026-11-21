<?php

declare(strict_types=1);

/**
 * Acceptance checks for the protected Bitrix export of the relational event
 * content change. Runs as plain PHP CLI inside the bitrix container (no CMS
 * bootstrap): modes "initial" validate structure and save a snapshot,
 * "stable" checks byte-identical re-exports, "compare" checks that a repeat
 * seed kept the editorial changes.
 */

if (PHP_SAPI !== 'cli') {
    throw new RuntimeException('CLI-only');
}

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

$byTitle = [];
foreach ($document['items'] as $item) {
    foreach (['sourceId', 'sourceVersion', 'published', 'startsAt', 'timezone', 'capacity', 'format', 'cityCode', 'topicCode', 'translations', 'venue', 'speakers'] as $key) {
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
    $byTitle[$item['translations']['ru']['title'] ?? ''] = $item;
}

$expectEvent = static function (string $title, array $checks) use ($byTitle, $fail): void {
    if (!isset($byTitle[$title])) {
        $fail('expected event "'.$title.'" is missing from the export');

        return;
    }
    $item = $byTitle[$title];
    foreach ($checks as $label => $predicate) {
        if (!$predicate($item)) {
            $fail("event \"{$title}\": {$label}");
        }
    }
};

// The related-content check renames the demo event before the repeat-seed run.
$demoTitle = 'compare' === $mode ? 'Frontend Meetup (edited)' : 'Frontend Meetup';
$expectEvent($demoTitle, [
    'published' => static fn (array $i): bool => true === $i['published'],
    'venue in Moscow timezone' => static fn (array $i): bool => null !== $i['venue'] && 'Europe/Moscow' === $i['venue']['timezone'],
    'one speaker at position 0' => static fn (array $i): bool => 1 === count($i['speakers']) && 0 === $i['speakers'][0]['position'],
    'speaker has own version' => static fn (array $i): bool => is_int($i['speakers'][0]['sourceVersion'] ?? null),
    'partial EN: title present, description null' => static fn (array $i): bool => null !== $i['translations']['en']['title'] && null === $i['translations']['en']['description'],
]);

$expectEvent('Backend Conference', [
    'price in minor units' => static fn (array $i): bool => 250000 === $i['priceAmountMinor'] && 'RUB' === $i['priceCurrency'],
    'registration opens earlier' => static fn (array $i): bool => null !== $i['registrationOpensAt'],
    'two speakers ordered' => static fn (array $i): bool => 2 === count($i['speakers']) && [0, 1] === array_column($i['speakers'], 'position'),
    'venue in Vladivostok timezone' => static fn (array $i): bool => null !== $i['venue'] && 'Asia/Vladivostok' === $i['venue']['timezone'],
    'full EN translation' => static fn (array $i): bool => null !== $i['translations']['en']['description'],
]);

$expectEvent('Design Sprint', [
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
        $afterByTitle = [];
        foreach ($document['items'] as $item) {
            $afterByTitle[$item['translations']['ru']['title'] ?? ''] = $item;
        }
        if (count($before['items']) !== count($document['items'])) {
            $fail('repeat seed changed the number of exported events');
        }
        foreach ($before['items'] as $old) {
            $new = $afterByTitle[$old['translations']['ru']['title']] ?? null;
            if (null === $new) {
                // The demo event title is edited by the acceptance run: look it up by sourceId.
                foreach ($document['items'] as $candidate) {
                    if ($candidate['sourceId'] === $old['sourceId']) {
                        $new = $candidate;

                        break;
                    }
                }
            }
            if (null === $new) {
                $fail('repeat seed dropped event '.$old['sourceId']);

                continue;
            }
            foreach (['startsAt', 'timezone', 'capacity', 'format', 'cityCode', 'topicCode', 'priceAmountMinor', 'priceCurrency', 'registrationOpensAt', 'translations'] as $key) {
                if ($old[$key] !== $new[$key]) {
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

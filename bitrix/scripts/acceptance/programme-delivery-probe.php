<?php

declare(strict_types=1);

require '/opt/eventhub/bootstrap.php';
require __DIR__.'/AdminFormClient.php';

use EventHub\Content\EventRepository;

set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, (string) $error."\n");
    exit(1);
});

$command = $argv[1] ?? '';
$token = $argv[2] ?? '';
if (!preg_match('/^[a-f0-9]{24}$/D', $token)) {
    throw new RuntimeException('A unique acceptance token is required');
}
$file = sys_get_temp_dir().'/eventhub-programme-'.$token.'.json';
$repository = new EventRepository();
$readState = static function () use ($file): array {
    return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
};
$withoutVersions = static function (array $snapshots): array {
    foreach ($snapshots as &$event) {
        unset($event['sourceVersion']);
        foreach ($event['speakers'] as &$speaker) {
            unset($speaker['sourceVersion']);
        }
        unset($speaker);
        if ($event['venue'] !== null) {
            unset($event['venue']['sourceVersion']);
        }
    }
    unset($event);

    return $snapshots;
};
$http = static function (string $url, int $timeout = 15): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => $timeout, CURLOPT_NOPROXY => '*']);
    $body = curl_exec($curl);
    if ($body === false) {
        throw new RuntimeException('Acceptance HTTP failed: '.curl_error($curl));
    }

    return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
};
$html = static function (string $body): array {
    $xpath = AdminFormClient::document($body);
    $texts = static function (string $query, ?DOMNode $context = null) use ($xpath): array {
        $values = [];
        foreach ($xpath->query($query, $context) as $node) {
            $values[] = trim($node->textContent);
        }

        return $values;
    };

    $cards = [];
    foreach ($xpath->query('//li[@data-event-id]') as $node) {
        $cards[$node->getAttribute('data-event-id')] = [
            'title' => $texts('.//h2', $node),
            'description' => $texts('.//*[@data-event-card-description]', $node),
            'classification' => $texts('.//*[@data-event-classification]', $node),
        ];
    }
    $options = [];
    foreach (['city', 'topic'] as $kind) {
        foreach ($xpath->query('//select[@id="catalog-'.$kind.'"]/option') as $node) {
            $options[$kind][$node->getAttribute('value')] = trim($node->textContent);
        }
    }

    return [
        'title' => $texts('//h1'), 'lead' => $texts('//*[@data-event-lead]'),
        'body' => $texts('//section[@aria-labelledby="event-about"]/p'),
        'programme' => $texts('//section[@aria-labelledby="event-programme"]//li'),
        'programmeDescriptions' => $texts('//section[@aria-labelledby="event-programme"]//li//p'),
        'classification' => $texts('//header//*[@data-event-classification]/span'),
        'interval' => $texts('//*[@data-event-interval]'), 'duration' => $texts('//*[@data-event-duration]'),
        'speakers' => $texts('//section[@aria-labelledby="event-speakers"]//h3'),
        'bios' => $texts('//section[@aria-labelledby="event-speakers"]//li//p'),
        'venue' => $texts('//section[@aria-labelledby="event-venue"]//h3'),
        'address' => $texts('//section[@aria-labelledby="event-venue"]//p'),
        'cards' => $cards, 'options' => $options,
    ];
};

if ($command === 'begin') {
    if (is_file($file)) {
        throw new RuntimeException('Acceptance state already exists');
    }
    $contexts = [];
    foreach (['event' => ['eventhub-events', 'eventhub-demo'], 'speaker' => ['eventhub-speakers', 'eventhub-speaker-anna'], 'venue' => ['eventhub-venues', 'eventhub-venue-moscow']] as $kind => [$blockXmlId, $elementXmlId]) {
        $block = CIBlock::GetList([], ['XML_ID' => $blockXmlId])->Fetch();
        $element = CIBlockElement::GetList([], ['IBLOCK_ID' => $block['ID'], '=XML_ID' => $elementXmlId])->Fetch();
        $client = new AdminFormClient((int) $block['ID']);
        $contexts[$kind] = ['blockId' => (int) $block['ID'], 'id' => (int) $element['ID'], 'fields' => $client->fields((int) $element['ID'])];
    }
    $snapshots = $repository->export();
    foreach ($snapshots as $snapshot) {
        $id = (int) $snapshot['sourceId'];
        if ($id === $contexts['event']['id']) {
            continue;
        }
        $client = new AdminFormClient($contexts['event']['blockId']);
        $contexts['event:'.$id] = [
            'blockId' => $contexts['event']['blockId'], 'id' => $id, 'fields' => $client->fields($id),
        ];
    }
    $state = ['contexts' => $contexts, 'snapshots' => $snapshots];
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    echo json_encode($state, JSON_THROW_ON_ERROR);
} elseif ($command === 'edit') {
    $state = $readState();
    $input = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $context = $state['contexts'][$input['kind']];
    $client = new AdminFormClient($context['blockId']);
    $properties = $input['properties'] ?? [];
    foreach ($properties as $code => &$value) {
        $property = CIBlockProperty::GetList([], ['IBLOCK_ID' => $context['blockId'], 'CODE' => $code])->Fetch();
        if ($property['PROPERTY_TYPE'] === 'L' && is_string($value) && $value !== '') {
            $enum = CIBlockPropertyEnum::GetList([], ['PROPERTY_ID' => $property['ID'], 'XML_ID' => $value])->Fetch();
            if (!$enum) {
                throw new RuntimeException('Unknown enum '.$code.'='.$value);
            }
            $value = (string) $enum['ID'];
        }
    }
    unset($value);
    $fields = array_key_exists('programmeItems', $input)
        ? $client->withProgramme($context['id'], $input['programmeItems'])
        : $client->withProperties($context['id'], $properties);
    foreach ($fields as &$field) {
        if (array_key_exists($field[0], $input['fields'] ?? [])) {
            $field[1] = $input['fields'][$field[0]];
        }
    }
    unset($field);
    $client->submit($context['id'], $fields);
    echo json_encode($repository->export(), JSON_THROW_ON_ERROR);
} elseif ($command === 'read') {
    $input = json_decode((string) stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $result = ['snapshots' => $repository->export()];
    foreach ($input['requests'] ?? [] as $key => $request) {
        [$status, $body] = $http($request['url'], $input['timeout'] ?? 15);
        $result[$key] = ['status' => $status, 'data' => $request['html'] ?? false ? $html($body) : json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
    }
    echo json_encode($result, JSON_THROW_ON_ERROR);
} elseif ($command === 'restore') {
    $state = $readState();
    foreach (array_reverse($state['contexts']) as $context) {
        $client = new AdminFormClient($context['blockId']);
        $current = $client->fields($context['id']);
        $sessid = array_values(array_filter($current, static fn (array $field): bool => $field[0] === 'sessid'));
        $fields = array_values(array_filter($context['fields'], static fn (array $field): bool => $field[0] !== 'sessid'));
        $client->submit($context['id'], array_merge($fields, $sessid));
    }
    $snapshots = $repository->export();
    if ($withoutVersions($snapshots) !== $withoutVersions($state['snapshots'])) {
        fwrite(STDERR, json_encode(['expected' => $withoutVersions($state['snapshots']), 'actual' => $withoutVersions($snapshots)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
        throw new RuntimeException('CMS originals were not restored; recovery state retained at '.$file);
    }
    echo json_encode($snapshots, JSON_THROW_ON_ERROR);
} elseif ($command === 'seed-check') {
    $before = $repository->export();
    ob_start();
    require '/opt/eventhub/seed.php';
    ob_end_clean();
    if ($before !== $repository->export()) {
        throw new RuntimeException('Repeat seed changed editorial content, ID or version');
    }
    echo json_encode(['unchanged' => true], JSON_THROW_ON_ERROR);
} else {
    throw new RuntimeException('Unknown command');
}

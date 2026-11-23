<?php

declare(strict_types=1);

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$manager = $container->get(EntityManagerInterface::class);
$response = new MockResponse(json_encode([
    'schemaVersion' => 2,
    'items' => [[
        'sourceId' => $argv[1],
        'sourceVersion' => (int) $argv[3],
        'published' => true,
        'startsAt' => '2026-12-15T18:00:00+03:00',
        'timezone' => 'Europe/Moscow',
        'capacity' => 100,
        'format' => '',
        'cityCode' => '',
        'topicCode' => '',
        'priceAmountMinor' => null,
        'priceCurrency' => null,
        'registrationOpensAt' => null,
        'organizerId' => null,
        'coverImageUrl' => null,
        'translations' => [
            'ru' => ['title' => $argv[2], 'description' => '', 'programme' => null],
        ],
        'venue' => null,
        'speakers' => [],
    ]],
], JSON_THROW_ON_ERROR));
$service = new SyncEvents(
    new BitrixEventSource(new MockHttpClient($response), 'https://bitrix.example.test/events', 'test-secret'),
    new ImportEvent($manager),
    $manager,
);
// The barrier precedes the per-event lock so both processes can start concurrently.
fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    throw new \RuntimeException('Concurrent import barrier was not released');
}
fwrite(STDOUT, 'Imported: '.json_encode($service->syncOne($argv[1])->total())."\n");
$kernel->shutdown();

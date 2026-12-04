<?php

declare(strict_types=1);

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Kernel;
use Doctrine\DBAL\Connection;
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
        'published' => 'unpublish' !== ($argv[6] ?? null),
        'startsAt' => $argv[4] ?? '2026-12-15T18:00:00+03:00',
        'timezone' => $argv[5] ?? 'Europe/Moscow',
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
    $container->get(ImportEvent::class),
    $manager,
);
// The barrier precedes the per-event lock so both processes can start concurrently.
$db = $container->get(Connection::class);
$db->executeStatement("SET statement_timeout = '10s'");
fwrite(STDOUT, 'READY:'.$db->fetchOne('SELECT pg_backend_pid()')."\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    throw new \RuntimeException('Concurrent import barrier was not released');
}
// Внешняя транзакция позволяет проверить отмену, ожидающую commit импорта.
$hold = 'hold' === ($argv[6] ?? null);
if ($hold) {
    $db->beginTransaction();
}
fwrite(STDOUT, 'Imported: '.json_encode($service->syncOne($argv[1])->total())."\n");
fflush(STDOUT);
if ($hold) {
    if ("COMMIT\n" !== fgets(STDIN)) {
        throw new RuntimeException('Барьер фиксации импорта не открыт.');
    }
    $db->commit();
}
$kernel->shutdown();

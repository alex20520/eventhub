<?php

declare(strict_types=1);

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$manager = $container->get(EntityManagerInterface::class);
$manager->getEventManager()->addEventListener([Events::onFlush], new class {
    private bool $firstFlush = true;

    public function onFlush(OnFlushEventArgs $event): void
    {
        if (!$this->firstFlush || [] === $event->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions()) {
            return;
        }
        $this->firstFlush = false;
        // Both imports have scheduled their INSERTs before either one runs.
        fwrite(STDOUT, "READY\n");
        fflush(STDOUT);
        if ("GO\n" !== fgets(STDIN)) {
            throw new \RuntimeException('Shared speaker barrier was not released');
        }
    }
});

$response = new MockResponse(json_encode([
    'schemaVersion' => 2,
    'items' => [[
        'sourceId' => $argv[1],
        'sourceVersion' => 1,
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
        'venue' => [
            'sourceId' => 'venue-race',
            'sourceVersion' => (int) $argv[3],
            'name' => $argv[4],
            'nameEn' => 'EN '.$argv[4],
            'address' => 'Address',
            'addressEn' => (int) $argv[3] === 5 ? '' : 'Stale address',
        ],
        'speakers' => [[
            'sourceId' => 'spk-race',
            'sourceVersion' => (int) $argv[3],
            'position' => 0,
            'name' => $argv[4],
            'nameEn' => 'EN '.$argv[4],
            'bioRu' => null,
            'bioEn' => null,
            'photoUrl' => null,
        ]],
    ]],
], JSON_THROW_ON_ERROR));
$service = new SyncEvents(
    new BitrixEventSource(new MockHttpClient($response), 'https://bitrix.example.test/events', 'test-secret'),
    new ImportEvent($manager),
    $manager,
);
fwrite(STDOUT, 'Imported: '.json_encode($service->sync()->total())."\n");
$kernel->shutdown();

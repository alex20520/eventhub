<?php

declare(strict_types=1);

use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Repository\EventRepository;
use App\Event\SyncEvents;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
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
        // Both imports have observed the missing ID before either INSERT starts.
        fwrite(STDOUT, "READY\n");
        fflush(STDOUT);
        if ("GO\n" !== fgets(STDIN)) {
            throw new \RuntimeException('Concurrent import barrier was not released');
        }
    }
});

$response = new MockResponse(json_encode([
    'schemaVersion' => 1,
    'items' => [[
        'sourceId' => $argv[1],
        'title' => $argv[2],
        'description' => '',
        'startsAt' => '2026-12-15T18:00:00+03:00',
        'timezone' => 'Europe/Moscow',
        'capacity' => 100,
    ]],
], JSON_THROW_ON_ERROR));
$service = new SyncEvents(
    new BitrixEventSource(new MockHttpClient($response), 'https://bitrix.example.test/events', 'test-secret'),
    $container->get(EventRepository::class),
    $manager,
    $container->get(ManagerRegistry::class),
);
fwrite(STDOUT, 'Imported: '.$service->sync()."\n");
$kernel->shutdown();

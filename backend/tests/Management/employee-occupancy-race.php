<?php

declare(strict_types=1);

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Kernel;
use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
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
$db = $container->get(Connection::class);
$manager = $container->get(EntityManagerInterface::class);
$eventId = $argv[1];

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    throw new RuntimeException('Не пройден барьер начала гонки.');
}

try {
    for ($occupied = 3; $occupied <= 12; ++$occupied) {
        // Импорт и создание фиксируются вместе: в каждом допустимом снимке
        // capacity = occupied * 10. Разные SQL-снимки нарушат эту связь.
        $db->transactional(function () use ($container, $db, $manager, $eventId, $occupied): void {
            $source = new BitrixEventSource(new MockHttpClient(new MockResponse(json_encode([
                'schemaVersion' => 2,
                'items' => [[
                    'sourceId' => $eventId, 'sourceVersion' => $occupied, 'published' => true,
                    'startsAt' => new DateTimeImmutable('+30 days')->format(DATE_ATOM),
                    'timezone' => 'Europe/Moscow', 'capacity' => $occupied * 10,
                    'format' => 'online', 'cityCode' => 'msk', 'topicCode' => 'tech',
                    'priceAmountMinor' => null, 'priceCurrency' => null, 'registrationOpensAt' => null,
                    'organizerId' => null, 'coverImageUrl' => null,
                    'translations' => ['ru' => ['title' => 'Митап', 'description' => '', 'programme' => null]],
                    'venue' => null, 'speakers' => [],
                ]],
            ], JSON_THROW_ON_ERROR))), 'https://bitrix.example.test/events', 'test-secret');
            $sync = new SyncEvents($source, $container->get(ImportEvent::class), $manager);
            if (1 !== $sync->syncOne($eventId)->applied) {
                throw new RuntimeException('Импорт не применился.');
            }
            $email = $eventId.'-'.$occupied.'@example.test';
            $actor = (string) $db->fetchOne("INSERT INTO identity_user(id,normalized_email)
                VALUES(gen_random_uuid(),?) RETURNING id", [$email]);
            $result = $container->get(CreateRegistration::class)->create($actor, $email, $eventId, [new SeatParticipant('Участник гонки', $email)], null);
            if ('confirmed' !== $result->seats[0]->status->value) {
                throw new RuntimeException('Место не подтверждено.');
            }
            usleep(30000);
        });
        $manager->clear();
        usleep(30000);
    }
    fwrite(STDOUT, "DONE:10\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error::class.': '.$error->getMessage()."\n");
    exit(1);
} finally {
    $kernel->shutdown();
}

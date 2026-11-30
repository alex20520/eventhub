<?php

declare(strict_types=1);

/**
 * Участник гонки за места: отдельный процесс со своим соединением с базой.
 *
 * Аргументы:
 *   seat <sourceId> <email>                       — заявка на своё место
 *   group <sourceId> <authorEmail> <email>        — заявка от имени представителя
 *   capacity <sourceId> <capacity>                — импорт с объявленной вместимостью
 *   payment <groupId> <clientKey> <authorId>      — попытка оплаты с отдельным клиентским ключом
 *
 * Процесс печатает READY, ждёт строку GO из stdin (общий барьер) и печатает
 * итог: OK, IMPORTED:<capacity> или REJECTED:<причина>.
 */

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Identity\Participant;
use App\Kernel;
use App\Payment\CreateGroupPayment;
use App\Registration\CreateRegistration;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$mode = $argv[1] ?? '';
$sourceId = $argv[2] ?? '';
$value = $argv[3] ?? '';
$participantEmail = $argv[4] ?? $value;

if ('' === $mode || '' === $sourceId || '' === $value || !in_array($mode, ['seat', 'group', 'capacity', 'payment'], true)) {
    fwrite(STDERR, "Usage: registration-race.php <seat|group|capacity|payment> <sourceId|groupId> <email|capacity|clientKey> [participantEmail|authorId] [idempotencyKey]\n");
    exit(2);
}
if ('payment' === $mode && '' === ($argv[4] ?? '')) {
    fwrite(STDERR, "Usage: registration-race.php payment <groupId> <clientKey> <authorId>\n");
    exit(2);
}

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(Connection::class);
if (false !== ($application = getenv('REGISTRATION_RACE_NAME'))) {
    $connection->fetchOne("SELECT set_config('application_name', ?, false)", [$application]);
}

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    fwrite(STDERR, "Barrier was not released\n");
    exit(2);
}

try {
    if ('payment' === $mode) {
        $gatewayCalls = 0;
        $gateway = new MockHttpClient(function (string $method, string $url, array $options) use ($connection, &$gatewayCalls): MockResponse {
            if ($connection->isTransactionActive()) {
                throw new RuntimeException('gateway call inside a database transaction');
            }
            $locked = (int) $connection->fetchOne(
                "SELECT count(*) FROM pg_locks l JOIN pg_class c ON c.oid = l.relation
                 WHERE c.relname = 'event_content' AND l.pid = pg_backend_pid() AND l.mode = 'RowShareLock'",
            );
            if (0 !== $locked) {
                throw new RuntimeException('gateway call while holding the event row lock');
            }
            ++$gatewayCalls;
            $body = json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR);
            $id = 'gw-'.substr(hash('sha256', (string) $options['body']), 0, 12);

            return new MockResponse(json_encode([
                'id' => $id,
                'status' => 'pending',
                'paid' => false,
                'amount' => $body['amount'],
                'refunded_amount' => ['value' => '0.00', 'currency' => $body['amount']['currency']],
                'description' => $body['description'],
                'metadata' => $body['metadata'],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$id],
                'created_at' => '2026-11-30T09:00:00Z',
                'expires_at' => '2026-11-30T10:00:00Z',
                'test' => true,
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });
        $container->set('http_client', $gateway);
        $payment = $container->get(CreateGroupPayment::class)->create(
            new Participant((string) $argv[4], 'race-payment@example.org', ['ROLE_PARTICIPANT'], 'race', (new DateTimeImmutable('+1 hour'))->format(DATE_ATOM)),
            $sourceId,
            1,
            $value,
        );
        $row = $connection->fetchAssociative(
            "SELECT id::text AS payment_id, status, gateway_payment_id, idempotency_key, convert_from(request_body, 'UTF8') AS request_body
             FROM payment WHERE group_id = ? ORDER BY attempt_number LIMIT 1",
            [$sourceId],
        );
        fwrite(STDOUT, 'RESULT:'.json_encode([
            'http' => $payment->statusCode,
            'paymentId' => $payment->payment->paymentId,
            'status' => $payment->payment->status,
            'redirectUrl' => $payment->payment->redirectUrl,
            'gatewayPaymentId' => $row['gateway_payment_id'] ?? null,
            'gatewayKey' => $row['idempotency_key'] ?? null,
            'requestBody' => $row['request_body'] ?? null,
            'gatewayCalls' => $gatewayCalls,
        ], JSON_THROW_ON_ERROR)."\n");
        fwrite(STDOUT, 'OK:'.$payment->payment->paymentId."\n");
    } elseif ('seat' === $mode || 'group' === $mode) {
        $authorEmail = strtolower($value);
        $authorId = $connection->fetchOne('SELECT id FROM identity_user WHERE normalized_email = ?', [$authorEmail]);
        $authorId = (string) ($authorId ?: $connection->fetchOne(
            'INSERT INTO identity_user (id, normalized_email) VALUES (gen_random_uuid(), ?)
             ON CONFLICT (normalized_email) DO UPDATE SET normalized_email = EXCLUDED.normalized_email RETURNING id',
            [$authorEmail],
        ));

        $result = $container->get(CreateRegistration::class)->create(
            $authorId,
            $authorEmail,
            $sourceId,
            [new SeatParticipant('Участник гонки', strtolower($participantEmail))],
            $argv[5] ?? null,
        );
        fwrite(STDOUT, 'RESULT:'.json_encode($result->snapshot(), JSON_THROW_ON_ERROR)."\n");
        fwrite(STDOUT, 'OK:'.$result->groupId."\n");
    } else {
        for ($iteration = 0; $iteration < (int) ($argv[4] ?? 1); ++$iteration) {
        $capacity = (int) $value * (0 === $iteration % 2 ? 1 : 2);
        $response = new MockResponse(json_encode([
            'schemaVersion' => 2,
            'items' => [[
                'sourceId' => $sourceId,
                'sourceVersion' => 2 + $iteration,
                'published' => true,
                'startsAt' => (new DateTimeImmutable('+30 days'))->format('c'),
                'timezone' => 'Europe/Moscow',
                'capacity' => $capacity,
                'format' => 'online',
                'cityCode' => 'msk',
                'topicCode' => 'tech',
                'priceAmountMinor' => null,
                'priceCurrency' => null,
                'registrationOpensAt' => null,
                'organizerId' => null,
                'coverImageUrl' => null,
                'translations' => ['ru' => ['title' => 'Митап', 'description' => '', 'programme' => null]],
                'venue' => null,
                'speakers' => [],
            ]],
        ], JSON_THROW_ON_ERROR));
        $sync = new SyncEvents(
            new BitrixEventSource(new MockHttpClient($response), 'https://bitrix.example.test/events', 'test-secret'),
            $container->get(ImportEvent::class),
            $container->get(EntityManagerInterface::class),
        );
        $sync->syncOne($sourceId);
        if (isset($argv[4])) {
            usleep(20000);
        }
        }
        fwrite(STDOUT, 'IMPORTED:'.$value."\n");
    }
} catch (RegistrationRejected $rejection) {
    fwrite(STDOUT, 'REJECTED:'.$rejection->reason."\n");
} catch (Throwable $throwable) {
    fwrite(STDERR, $throwable::class.': '.$throwable->getMessage()."\n");
    exit(1);
}

$kernel->shutdown();
exit(0);

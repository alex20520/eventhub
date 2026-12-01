<?php

declare(strict_types=1);

use App\Identity\Participant;
use App\Kernel;
use App\Registration\CancelRegistration;
use App\Registration\Exception\CancellationRejected;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$db->executeStatement("SET statement_timeout = '10s'");
fwrite(STDOUT, 'READY:'.$db->fetchOne('SELECT pg_backend_pid()')."\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    throw new RuntimeException('Барьер отмены не открыт.');
}

try {
    $result = $container->get(CancelRegistration::class)->cancel(
        new Participant($argv[2], $argv[3], ['ROLE_PARTICIPANT'], 'boundary', ''),
        $argv[1],
        $argv[4] ?? null,
    );
    fwrite(STDOUT, 'RESULT:'.json_encode([
        'accepted' => true,
        'cancelledAt' => $result->cancelledAt->format('Y-m-d H:i:s.uP'),
        'cancellationId' => $result->cancellationId,
        'actorId' => $result->actorId,
    ], JSON_THROW_ON_ERROR)."\n");
} catch (CancellationRejected $rejection) {
    fwrite(STDOUT, 'RESULT:'.json_encode([
        'accepted' => false,
        'reason' => $rejection->reason,
        'status' => $rejection->statusCode,
        'details' => $rejection->details,
    ], JSON_THROW_ON_ERROR)."\n");
} finally {
    $kernel->shutdown();
}

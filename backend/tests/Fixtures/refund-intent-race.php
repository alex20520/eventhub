<?php

declare(strict_types=1);

/**
 * Участник гонки за намерение возврата: отдельный процесс со своим соединением.
 *
 * Аргументы: <paymentId> <reason> <registrationId|-> <amountMinor>.
 * Процесс печатает READY, ждёт строку GO из stdin (общий барьер) и печатает
 * итог: `OK:<refundId>:<created|existing>` или `REJECTED:<код отказа>`.
 */

use App\Kernel;
use App\Payment\RefundReason;
use App\Payment\RefundRejected;
use App\Payment\RefundRequest;
use App\Payment\ReserveRefundIntent;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

$paymentId = $argv[1] ?? '';
$reasonValue = $argv[2] ?? '';
$registrationId = $argv[3] ?? '-';
$amountMinor = $argv[4] ?? '';

if ('' === $paymentId || '' === $reasonValue || '' === $amountMinor) {
    fwrite(STDERR, "Usage: refund-intent-race.php <paymentId> <reason> <registrationId|-> <amountMinor>\n");
    exit(2);
}

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$connection = $container->get(Connection::class);
if (false !== ($application = getenv('REFUND_RACE_NAME'))) {
    $connection->fetchOne("SELECT set_config('application_name', ?, false)", [$application]);
}

fwrite(STDOUT, "READY\n");
fflush(STDOUT);
if ("GO\n" !== fgets(STDIN)) {
    fwrite(STDERR, "Barrier was not released\n");
    exit(2);
}

try {
    $result = $container->get(ReserveRefundIntent::class)->reserve(new RefundRequest(
        $paymentId,
        RefundReason::from($reasonValue),
        '-' === $registrationId ? null : $registrationId,
        (int) $amountMinor,
    ));
    fwrite(STDOUT, 'OK:'.$result->refund->getId().':'.($result->created ? 'created' : 'existing')."\n");
} catch (RefundRejected $rejection) {
    fwrite(STDOUT, 'REJECTED:'.$rejection->reason."\n");
} catch (Throwable $throwable) {
    fwrite(STDERR, $throwable::class.': '.$throwable->getMessage()."\n");
    exit(1);
}

$kernel->shutdown();
exit(0);

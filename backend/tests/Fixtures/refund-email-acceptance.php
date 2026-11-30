<?php

declare(strict_types=1);

/**
 * Приёмка задачи 2.4: письмо «Оплата возвращена» через реальный SMTP в Mailpit.
 *
 * В изолированной тестовой БД готовятся событие, представитель, место, списанный
 * платёж и намерение возврата; одно подписанное уведомление refund.succeeded
 * дважды доставляется в настоящий HTTP-колбэк, затем запускаются реальные
 * worker-команды и письмо сверяется в Mailpit. Шлюз не вызывается: уведомление
 * синтетическое и подписано секретом PAYMENT_GATEWAY_SECRET из окружения.
 *
 * Запуск и требования — в REFUND-EMAIL-ACCEPTANCE.md.
 */

use App\Kernel;
use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
use App\Payment\ReserveRefundIntent;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');

const SEAT_PRICE = 9900;
const MAILPIT_URL = 'http://mailpit:8025';

$kernel = new Kernel('test', true);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$em = $container->get(EntityManagerInterface::class);

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$secret = $_ENV['PAYMENT_GATEWAY_SECRET'] ?? $_SERVER['PAYMENT_GATEWAY_SECRET'] ?? getenv('PAYMENT_GATEWAY_SECRET');
$assert(is_string($secret) && '' !== $secret, 'PAYMENT_GATEWAY_SECRET не задан в окружении или в .env.');

// Изолированная БД: чужие ожидающие задачи не сдвигаются, проход останавливается.
$pending = (int) $db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'pending'");
$assert(0 === $pending, 'В БД уже есть '.$pending.' ожидающих писем: завершите или уберите свой прошлый прогон.');

$fixtures = new class($db) {
    use RegistrationFixtures;

    public function __construct(Connection $db)
    {
        $this->db = $db;
    }

    /** @return array{0: string, 1: string, 2: string} представитель, группа и истёкшее место */
    public function seed(string $sourceId, string $recipient, string $participant): array
    {
        $this->seedEvent($sourceId, [
            'startsAt' => '2030-05-04 12:30:00+00',
            'timezone' => 'Europe/Moscow',
            'priceAmountMinor' => SEAT_PRICE,
            'priceCurrency' => 'RUB',
        ]);
        $authorId = $this->seedUser($recipient);
        $groupId = $this->seedGroup($sourceId, $authorId);
        $seatId = $this->seedSeat($sourceId, $participant, $authorId, [
            'status' => 'expired',
            'groupId' => $groupId,
            'holdCreatedAt' => (new DateTimeImmutable('-30 minutes'))->format('Y-m-d H:i:sP'),
            'holdExpiresAt' => (new DateTimeImmutable('-15 minutes'))->format('Y-m-d H:i:sP'),
        ]);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?", [SEAT_PRICE, $seatId]);

        return [$authorId, $groupId, $seatId];
    }
};

$runId = bin2hex(random_bytes(5));
$sourceId = 'refund-email-acceptance-'.$runId;
$recipient = 'refund-email-acceptance-'.$runId.'@example.org';

[, $groupId, $seatId] = $fixtures->seed($sourceId, $recipient, 'refund-email-participant-'.$runId.'@example.org');

$payment = Payment::offer(
    (string) $db->fetchOne('SELECT gen_random_uuid()'),
    $em->getReference(RegistrationGroup::class, $groupId),
    1,
    1,
    new DateTimeImmutable('+15 minutes'),
    'RUB',
    'eh-attempt-'.$runId,
    '{"attempt":"'.$sourceId.'"}',
    [[
        'id' => (string) $db->fetchOne('SELECT gen_random_uuid()'),
        'registration' => $em->getReference(Registration::class, $seatId),
        'amountMinor' => SEAT_PRICE,
    ]],
    new DateTimeImmutable(),
);
$em->persist($payment);
$em->flush();
$paymentId = $payment->getId();
$gatewayPaymentId = 'gw-refund-email-'.$runId;
$db->executeStatement(
    "UPDATE payment SET status = 'succeeded', gateway_payment_id = ?, captured_at = now() - interval '5 minutes',
            succeeded_at = now() - interval '4 minutes' WHERE id = ?",
    [$gatewayPaymentId, $paymentId],
);
$em->clear();

$refundId = $container->get(ReserveRefundIntent::class)->reserve(
    new RefundRequest($paymentId, RefundReason::LateCaptureUnrestored, $seatId, SEAT_PRICE),
)->refund->getId();
$externalRefundId = 'rf-'.$refundId;
$ownKey = 'refund:'.$refundId.':completed';

// Состояние после потерянного ответа POST: внешний ID восстановлен, результата ещё нет.
$refund = $em->find(Refund::class, $refundId);
$refund->linkGatewayRefundId($externalRefundId, new DateTimeImmutable());
$em->flush();
$em->clear();

echo "SEEDED event={$sourceId} payment={$paymentId} refund={$refundId} recipient={$recipient}\n";

$http = HttpClient::create();
$mailpitTotalBefore = (int) $http->request('GET', MAILPIT_URL.'/api/v1/messages?limit=1')->toArray()['total'];

$client = new KernelBrowser($kernel);
$application = new Application($kernel);

$notificationId = 'wh-acceptance-'.$runId;
$document = json_encode([
    'id' => $notificationId,
    'type' => 'notification',
    'event' => 'refund.succeeded',
    'created_at' => '2026-11-30T09:20:00.000Z',
    'object' => [
        'id' => $externalRefundId,
        'payment_id' => $gatewayPaymentId,
        'status' => 'succeeded',
        'amount' => ['value' => '99.00', 'currency' => 'RUB'],
        'description' => 'Возврат оплаты за невосстановленные места',
        'created_at' => '2026-11-30T09:20:00.000Z',
    ],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$signature = 'sha256='.hash_hmac('sha256', $document, $secret);

$receipts = [];
$expected = [false, true];
foreach ($expected as $attempt => $duplicate) {
    $client->request('POST', '/_internal/payment/notifications', [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_GATEWAY_EVENT_ID' => $notificationId,
        'HTTP_X_GATEWAY_SIGNATURE' => $signature,
    ], $document);
    $response = $client->getResponse();
    $assert(202 === $response->getStatusCode(), 'Доставка '.($attempt + 1).' вернула HTTP '.$response->getStatusCode().': '.$response->getContent());
    $receipt = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    $assert($duplicate === ($receipt['duplicate'] ?? null), 'Доставка '.($attempt + 1).' вернула duplicate='.json_encode($receipt['duplicate'] ?? null));
    $receipts[] = $receipt;

    $apply = new CommandTester($application->find('app:payment:apply'));
    $exitCode = $apply->execute(['--once' => true, '--limit' => 10]);
    $output = $apply->getDisplay();
    $assert(0 === $exitCode, 'app:payment:apply завершился с кодом '.$exitCode.': '.$output);
    $assert(str_contains($output, 0 === $attempt ? 'applied 1' : 'applied 0'), 'Неожиданный итог применения: '.$output);
    echo 'WEBHOOK '.($attempt + 1).': http=202 duplicate='.($duplicate ? 'true' : 'false').' applied='.(0 === $attempt ? 1 : 0)."\n";
}

$refundRow = $db->fetchAssociative('SELECT status, gateway_refund_id FROM refund WHERE id = ?', [$refundId]);
$assert(is_array($refundRow), 'Сохранённый возврат не найден.');
$assert('succeeded' === $refundRow['status'], 'Возврат не подтверждён: '.$refundRow['status']);
$assert($externalRefundId === $refundRow['gateway_refund_id'], 'Внешний refund.id изменился: '.$refundRow['gateway_refund_id']);

$jobs = $db->fetchAllAssociative(
    'SELECT deduplication_key, recipient_email, template, payload::text AS payload, status FROM email_delivery WHERE deduplication_key = ?',
    [$ownKey],
);
$assert(1 === count($jobs), 'Ожидалась одна задача письма, найдено '.count($jobs).'.');
$job = $jobs[0];
$assert('payment_refunded' === $job['template'], 'Шаблон задачи: '.$job['template']);
$assert($recipient === $job['recipient_email'], 'Получатель задачи: '.$job['recipient_email']);
$assert('pending' === $job['status'], 'Задача уже не ожидает отправки: '.$job['status']);
$payload = json_decode($job['payload'], true, 512, JSON_THROW_ON_ERROR);
$assert($refundId === ($payload['refund_id'] ?? null), 'В задаче другой возврат.');
$assert('99.00' === ($payload['amount'] ?? null) && 'RUB' === ($payload['currency'] ?? null), 'В задаче другая сумма или валюта.');
echo "JOB queued=1 template={$job['template']} amount={$payload['amount']} {$payload['currency']}\n";

$db->executeStatement('UPDATE email_delivery SET available_at = ? WHERE deduplication_key = ?', ['1900-01-01 00:00:00+00', $ownKey]);
$deliver = new CommandTester($application->find('app:email:work'));
$exitCode = $deliver->execute(['--once' => true]);
$assert(0 === $exitCode, 'app:email:work завершился с кодом '.$exitCode.': '.$deliver->getDisplay());

$sent = $db->fetchAssociative('SELECT status, attempts, last_error FROM email_delivery WHERE deduplication_key = ?', [$ownKey]);
$assert(is_array($sent), 'Задача письма исчезла после отправки.');
$assert('sent' === $sent['status'] && null === $sent['last_error'], 'Письмо не отправлено: '.json_encode($sent));
echo "EMAIL delivered attempts={$sent['attempts']}\n";

$search = $http->request('GET', MAILPIT_URL.'/api/v1/search', ['query' => ['query' => 'to:'.$recipient]])->toArray();
$assert(1 === $search['messages_count'], 'В Mailpit писем для получателя: '.$search['messages_count'].'.');
$detail = $http->request('GET', MAILPIT_URL.'/api/v1/message/'.$search['messages'][0]['ID'])->toArray();
$assert($recipient === ($detail['To'][0]['Address'] ?? null), 'Письмо получил другой адрес: '.($detail['To'][0]['Address'] ?? ''));
$text = (string) $detail['Text'];
$assert('Оплата возвращена' === $detail['Subject'], 'Тема письма: '.$detail['Subject']);
foreach (['К сожалению', 'Приносим извинения', 'Оплата возвращена: 99.00 RUB', 'Митап', '2030-05-04 15:30'] as $fragment) {
    $assert(str_contains($text, $fragment), 'В письме нет фрагмента «'.$fragment.'».');
}

$mailpitTotalAfter = (int) $http->request('GET', MAILPIT_URL.'/api/v1/messages?limit=1')->toArray()['total'];
$assert($mailpitTotalBefore + 1 === $mailpitTotalAfter, 'Ящик изменился не на одно письмо: '.$mailpitTotalBefore.' -> '.$mailpitTotalAfter);

echo "MAILPIT id={$detail['ID']} subject={$detail['Subject']} to={$recipient} matched=1 total={$mailpitTotalBefore}->{$mailpitTotalAfter}\n";
echo "BODY ".str_replace(["\r\n", "\n"], ' | ', trim($text))."\n";
echo "PASSED\n";

$kernel->shutdown();

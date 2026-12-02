<?php

declare(strict_types=1);

ini_set('zend.exception_ignore_args', '1');

use App\Kernel;
use App\Notification\DeliverEmail;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpClient\HttpClient;

require dirname(__DIR__, 2).'/vendor/autoload.php';
(new Dotenv())->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$db = $container->get(Connection::class);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$assert('test' === ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? null), 'Requires APP_ENV=test.');
$assert('http://gateway:8080' === ($_SERVER['PAYMENT_GATEWAY_URL'] ?? $_ENV['PAYMENT_GATEWAY_URL'] ?? null), 'Requires isolated gateway hostname.');
foreach (['identity_user', 'registration', 'event_content', 'payment', 'refund', 'payment_webhook'] as $table) {
    $assert(0 === (int) $db->fetchOne('SELECT count(*) FROM '.$table), 'Requires empty isolated database: '.$table);
}
$http = HttpClient::create(['timeout' => 10, 'max_redirects' => 0]);
$requests = 0;
$statuses = [];
$request = static function (string $method, string $path, int $expected, ?string $token = null, array $options = []) use ($http, $assert, &$requests, &$statuses): array {
    if (null !== $token) {
        $options['auth_bearer'] = $token;
    }
    $response = $http->request($method, 'http://api:8000'.$path, $options);
    $actual = $response->getStatusCode();
    ++$requests;
    $statuses[$actual] = ($statuses[$actual] ?? 0) + 1;
    $assert($actual === $expected, $method.' '.$path.': expected '.$expected.', got '.$actual);
    $assert(!isset($response->getHeaders(false)['location']), 'Unexpected redirect.');
    $raw = $response->getContent(false);

    return '' === $raw ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
};
$gateway = static function (string $method, string $path, array $options = []) use ($http, $assert): array {
    $options['auth_basic'] = [$_ENV['PAYMENT_GATEWAY_SHOP_ID'], $_ENV['PAYMENT_GATEWAY_SECRET']];
    $response = $http->request($method, 'http://gateway:8080'.$path, $options);
    $assert(200 === $response->getStatusCode(), 'Gateway request failed: '.$method.' '.$path);

    return $response->toArray();
};
$state = $gateway('GET', '/_admin/state');
$assert([] === $state['payments'] && [] === $state['refunds'], 'Requires empty isolated gateway.');
$chaos = static function (array $patch) use ($gateway): void {
    $gateway('PUT', '/_admin/chaos', ['json' => $patch]);
};
$command = static function (string $name) use ($assert): void {
    // Каждый запуск — новый процесс Payment, без переопределения контейнера сервисов.
    $process = proc_open([PHP_BINARY, 'bin/console', $name, '--once', '--limit=25', '--no-ansi'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
    $assert(is_resource($process), 'Cannot start Payment command.');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $assert(0 === $code, 'Payment command failed: '.$name.' (output withheld).');
    $assert('' === trim($err), 'Payment command wrote stderr (output withheld).');
    echo trim($out)."\n";
};
$waitForCallbacks = static function (string $type, int $count) use ($gateway, $assert): void {
    $deadline = hrtime(true) + 45_000_000_000;
    do {
        $deliveries = $gateway('GET', '/_admin/deliveries');
        $successes = array_filter($deliveries, static fn (array $d): bool => $type === $d['event'] && $d['ok']);
        if ($count === count($successes)) {
            return;
        }
        $assert(hrtime(true) < $deadline, 'Gateway signed callbacks did not arrive within deadline: '.$type);
        usleep(100_000);
    } while (true);
};
$tokens = [];
$worker = $container->get(DeliverEmail::class);
$login = static function (string $email) use ($request, $worker, $http, $assert, &$tokens): string {
    $request('POST', '/api/v1/auth/email-codes', 202, options: ['json' => ['email' => $email]]);
    $deadline = hrtime(true) + 10_000_000_000;
    while (!$worker->deliverNext()) {
        $assert(hrtime(true) < $deadline, 'Login email was not sent.');
        usleep(50_000);
    }
    $messages = $http->request('GET', 'http://mailpit:8025/api/v1/messages?limit=100')->toArray();
    $code = null;
    foreach ($messages['messages'] as $message) {
        if ($email === ($message['To'][0]['Address'] ?? null) && 'EventHub login code' === $message['Subject']) {
            $mail = $http->request('GET', 'http://mailpit:8025/api/v1/message/'.$message['ID'])->toArray();
            if (1 === preg_match('/code is: ([0-9]{6})/', $mail['Text'], $match)) {
                $code = $match[1];
            }
        }
    }
    $assert(null !== $code, 'Login code missing from real SMTP/Mailpit message.');
    $body = $request('POST', '/api/v1/auth/sessions', 201, options: ['json' => ['email' => $email, 'code' => $code]]);
    $tokens[] = $body['token'];

    return $body['token'];
};
$fixture = new class($db) {
    use RegistrationFixtures;
    public function __construct(Connection $db) { $this->db = $db; }
    public function event(string $id, string $start): void {
        $this->seedEvent($id, ['capacity' => 2, 'startsAt' => $start, 'priceAmountMinor' => 12345, 'priceCurrency' => 'RUB']);
    }
};
$run = 'payment-52-'.bin2hex(random_bytes(5));
$repEmail = $run.'-payer@example.test';
$memberEmail = $run.'-member@example.test';
$cancelPath = static fn (string $id): string => '/api/v1/registrations/'.$id.'/cancellation';
$statusPath = static fn (string $id): string => '/api/v1/registration-groups/'.$id.'/payment-status';
$payPath = static fn (string $id): string => '/api/v1/registration-groups/'.$id.'/payments';
$cases = [];
try {
    $rep = $login($repEmail);
    $member = $login($memberEmail);
    $repId = $db->fetchOne('SELECT id::text FROM identity_user WHERE normalized_email = ?', [$repEmail]);
    $memberId = $db->fetchOne('SELECT id::text FROM identity_user WHERE normalized_email = ?', [$memberEmail]);
    $assert($repId !== $memberId, 'Payer and cancelling member must differ.');
    foreach (['after_cancel', 'before_cancel_inside_24h', 'before_cancel_outside_24h'] as $index => $label) {
        $eventId = $run.'-'.$index;
        $fixture->event($eventId, (new DateTimeImmutable(2 === $index ? '+30 days' : '+2 hours'))->format(DATE_ATOM));
        $created = $request('POST', '/api/v1/registrations', 201, $rep, ['json' => ['eventId' => $eventId, 'participants' => [
            ['name' => 'Отменяющий коллега', 'email' => $memberEmail],
            ['name' => 'Остающийся коллега', 'email' => $run.'-other@example.test'],
        ]], 'headers' => ['Idempotency-Key' => 'create-'.$label]]);
        $group = $created['groupId'];
        [$seat, $other] = array_column($created['seats'], 'registrationId');
        $initial = $request('GET', $statusPath($group), 200, $rep);
        $hold = $initial['holdExpiresAt'];
        $assert(24690 === $initial['amountMinor'] && null !== $hold, 'Initial group snapshot differs.');
        $options = ['json' => ['paymentVersion' => 1], 'headers' => ['Idempotency-Key' => 'pay-'.$label]];
        if (0 === $index) {
            $chaos(['timeout_rate' => 1, 'timeout_commit_rate' => 1]);
        }
        $payment = $request('POST', $payPath($group), 0 === $index ? 202 : 201, $rep, $options);
        $paymentId = $payment['paymentId'];
        $identity = $db->fetchAssociative("SELECT idempotency_key, encode(request_body, 'hex') AS body FROM payment WHERE id = ?", [$paymentId]);
        if (0 === $index) {
            $assert('uncertain' === $payment['status'] && null === $payment['redirectUrl'], 'Lost creation answer must be uncertain.');
            $state = $gateway('GET', '/_admin/state');
            $assert(1 === count($state['payments']), 'Gateway did not commit exactly one payment before timeout.');
            $chaos(['timeout_rate' => 0]);
            $command('app:payment:reconcile');
            $payment = $request('POST', $payPath($group), 200, $rep, $options);
            $assert($paymentId === $payment['paymentId'] && 'pending' === $payment['status'], 'Restart did not recover original attempt.');
            $assert($identity === $db->fetchAssociative("SELECT idempotency_key, encode(request_body, 'hex') AS body FROM payment WHERE id = ?", [$paymentId]), 'Recovery changed gateway key/body.');
            $assert(1 === count($gateway('GET', '/_admin/state')['payments']), 'Recovery duplicated gateway payment.');
            echo "PASS creation timeout_commit: HTTP 202 uncertain -> fresh reconcile process -> same attempt/key/body and one gateway payment\n";
        }
        $assert($hold === $payment['holdExpiresAt'] && null !== $payment['redirectUrl'], 'Initial offer/deadline missing.');
        $gatewayId = $db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]);
        $external = $gateway('GET', '/v1/payments/'.$gatewayId);
        $assert(true === $external['test'] && '246.90' === $external['amount']['value'], 'Gateway must be test mode with original group amount.');
        $assert(str_ends_with($payment['redirectUrl'], '/pay/'.$gatewayId), 'Offer points to another gateway payment.');
        $assert(200 === $http->request('GET', $payment['redirectUrl'])->getStatusCode(), 'Actual gateway continuation page unavailable.');
        if (0 !== $index) {
            $external = $gateway('POST', '/v1/test/payments/'.$gatewayId.'/succeed');
        }
        if (2 === $index) {
            $waitForCallbacks('payment.succeeded', 3);
            $command('app:payment:apply');
            $paid = $request('GET', $statusPath($group), 200, $rep);
            $assert(null !== $paid['payment']['accountedAt'] && ['confirmed'] === array_values(array_unique(array_column($paid['seats'], 'status'))), 'Paid-group cancellation requires two truly confirmed seats.');
        }
        // Меняется только текущая цена события; денежные факты создаёт сам Payment.
        $db->executeStatement('UPDATE event_content SET price_amount_minor = 99999 WHERE source_id = ?', [$eventId]);
        $cancel = $request('POST', $cancelPath($seat), 200, $member, ['headers' => ['Idempotency-Key' => 'cancel-'.$label]]);
        $assert('cancelled' === $cancel['cancellation']['status'] && $memberId === $cancel['cancellation']['actorId'], 'Member cancellation failed.');
        $assert((2 === $index ? 'refund_pending' : 'awaiting_reconciliation') === $cancel['financial']['status'], 'Cancellation financial state differs.');
        $current = $request('GET', $statusPath($group), 200, $rep);
        $assert(12345 === $current['amountMinor'] && 2 === $current['paymentVersion'] && $hold === $current['holdExpiresAt'], 'Partial cancellation changed snapshots/deadline.');
        $assert(null === $current['offer'], 'Superseded offer is still advertised.');
        $seats = array_column($current['seats'], null, 'registrationId');
        $assert('cancelled' === $seats[$seat]['effectiveStatus'] && (2 === $index ? 'confirmed' : 'pending_payment') === $seats[$other]['effectiveStatus'], 'Cancellation affected sibling.');
        $cabinet = $request('GET', '/api/v1/ru/me/registration-groups/'.$group, 200, $rep)['group'];
        $assert($group === $cabinet['groupId'] && $hold === $cabinet['holdExpiresAt'] && 12345 === $cabinet['amountMinor'], 'Cabinet group disagrees with Payment.');
        if (0 === $index) {
            $replacement = $request('POST', $payPath($group), 201, $rep, ['json' => ['paymentVersion' => 2], 'headers' => ['Idempotency-Key' => 'replacement']]);
            $assert(12345 === $replacement['amountMinor'] && $hold === $replacement['holdExpiresAt'] && $replacement['redirectUrl'] !== $payment['redirectUrl'], 'Replacement amount/link/deadline mismatch.');
            $offered = $request('GET', $statusPath($group), 200, $rep)['offer'];
            $assert($replacement['paymentId'] === $offered['paymentId'] && $replacement['redirectUrl'] === $offered['redirectUrl'], 'Current continuation differs from replacement.');
            $assert(200 === $http->request('GET', $offered['redirectUrl'])->getStatusCode(), 'Replacement page unavailable.');
            $external = $gateway('POST', '/v1/test/payments/'.$gatewayId.'/succeed');
        }
        $assert(true === $external['paid'] && 'succeeded' === $external['status'], 'Gateway did not capture test money.');
        $captured = new DateTimeImmutable($external['captured_at']);
        $cancelled = new DateTimeImmutable($cancel['cancellation']['cancelledAt']);
        $assert(0 === $index ? $captured > $cancelled : $captured < $cancelled, 'Capture/cancellation factual order differs.');
        if (2 !== $index) {
            $assert(0 === (int) $db->fetchOne('SELECT count(*) FROM payment_webhook WHERE gateway_payment_id = ?', [$gatewayId]), 'Webhook was not delayed.');
        }
        $cases[$label] = compact('group', 'seat', 'other', 'paymentId', 'gatewayId', 'hold', 'cancel', 'external');
        echo 'PASS '.$label.' group='.$group.' payment='.$paymentId.' gateway='.$gatewayId.' capturedAt='.$external['captured_at'].' cancelledAt='.$cancel['cancellation']['cancelledAt'].' hold='.$hold." amount=24690 current=12345 actor=member payer=group_author\n";
    }
    $waitForCallbacks('payment.succeeded', 3);
    $assert(3 === (int) $db->fetchOne("SELECT count(*) FROM payment_webhook WHERE event_type = 'payment.succeeded'"), 'Signed successes were not durably accepted.');
    $command('app:payment:apply');
    foreach ($cases as $label => $case) {
        extract($case, EXTR_OVERWRITE);
        $status = $request('GET', $statusPath($group), 200, $rep);
        $assert('succeeded' === $status['payment']['status'] && null !== $status['payment']['accountedAt'] && null === $status['offer'], 'Signed capture was not accounted or offer remains.');
        $assert((new DateTimeImmutable($status['payment']['capturedAt'])) == new DateTimeImmutable($external['captured_at']), 'Capture precision was lost.');
        $assert($hold === $status['holdExpiresAt'], 'Application extended original hold.');
        $seats = array_column($status['seats'], null, 'registrationId');
        $assert('cancelled' === $seats[$seat]['status'] && 'confirmed' === $seats[$other]['status'], 'Late success restored cancelled member or lost sibling.');
        $read = $request('GET', '/api/v1/ru/me/registrations/'.$seat, 200, $member)['registration'];
        $expected = 'before_cancel_inside_24h' === $label ? 'no_refund' : 'refund_pending';
        $assert($expected === $read['financial']['status'], 'Wrong financial branch: '.$label);
        if ('no_refund' === $expected) {
            $assert('less_than_24_hours' === $read['financial']['reason'], 'Missing no-refund reason.');
            $assert(0 === (int) $db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Unexpected refund inside 24h.');
        } else {
            $refund = $db->fetchAssociative("SELECT amount_minor, currency, convert_from(request_body, 'UTF8') AS body FROM refund WHERE payment_id = ?", [$paymentId]);
            $body = json_decode($refund['body'], true, 512, JSON_THROW_ON_ERROR);
            $assert(12345 === (int) $refund['amount_minor'] && '123.45' === $body['amount']['value'] && $gatewayId === $body['payment_id'], 'Refund does not target original paid share/payment.');
            $assert(!array_key_exists('recipient', $body) && !array_key_exists('recipient_id', $body) && $repId === $db->fetchOne('SELECT created_by::text FROM registration_group WHERE id = ?', [$group]), 'Refund recipient differs from original payer.');
        }
        $repeat = $request('POST', $cancelPath($seat), 200, $member);
        $assert($cancel['cancellation'] === $repeat['cancellation'], 'Late webhook changed cancellation snapshot.');
        echo 'PASS signed late callback '.$label.' financial='.$expected.' cancelled seat retained; sibling confirmed; capture precision and original hold retained' ."\n";
    }
    $refundIdentity = $db->fetchAllAssociative("SELECT id::text, idempotency_key, encode(request_body, 'hex') AS body FROM refund ORDER BY id");
    $chaos(['timeout_rate' => 1, 'timeout_commit_rate' => 1]);
    $command('app:payment:refund');
    $assert(2 === (int) $db->fetchOne("SELECT count(*) FROM refund WHERE status = 'uncertain'"), 'Lost refund answers were not kept uncertain.');
    $state = $gateway('GET', '/_admin/state');
    $assert(2 === count($state['refunds']), 'Gateway did not commit exactly two refunds before timeouts.');
    $chaos(['timeout_rate' => 0]);
    $command('app:payment:refund');
    $command('app:payment:refund');
    $assert(2 === (int) $db->fetchOne("SELECT count(*) FROM refund WHERE status = 'succeeded'"), 'Fresh executor did not recover refunds.');
    $assert($refundIdentity === $db->fetchAllAssociative("SELECT id::text, idempotency_key, encode(request_body, 'hex') AS body FROM refund ORDER BY id"), 'Refund recovery changed durable key/body.');
    $state = $gateway('GET', '/_admin/state');
    $assert(2 === count($state['refunds']), 'Refund retries duplicated money.');
    $waitForCallbacks('refund.succeeded', 2);
    $command('app:payment:apply');
    // Повторяются точные байты настоящего события шлюза, без создания нового факта.
    $original = $db->fetchAssociative("SELECT gateway_event_id, encode(raw_body, 'hex') AS body FROM payment_webhook WHERE event_type = 'payment.succeeded' ORDER BY received_at, id LIMIT 1");
    $raw = hex2bin($original['body']);
    $replay = $request('POST', '/_internal/payment/notifications', 202, options: ['body' => $raw, 'headers' => [
        'Content-Type' => 'application/json', 'X-Gateway-Event-Id' => $original['gateway_event_id'],
        'X-Gateway-Signature' => 'sha256='.hash_hmac('sha256', $raw, $_ENV['PAYMENT_GATEWAY_SECRET']),
    ]]);
    $assert(true === $replay['duplicate'], 'Exact signed event replay was not recognized.');
    $command('app:payment:apply');
    $assert(5 === (int) $db->fetchOne('SELECT count(*) FROM payment_webhook'), 'Replay duplicated inbox events.');
    $assert(2 === (int) $db->fetchOne("SELECT count(*) FROM refund WHERE status = 'succeeded'"), 'Signed callback replay changed refund count.');
    echo "PASS actual signed refund callbacks + exact payment-event replay; inbox=5 refunds=2\n";
    foreach ($cases as $label => $case) {
        $expectedRefund = 'before_cancel_inside_24h' === $label ? '0.00' : '123.45';
        $external = $gateway('GET', '/v1/payments/'.$case['gatewayId']);
        $assert($expectedRefund === $external['refunded_amount']['value'], 'Gateway refunded a wrong amount: '.$label);
        $read = $request('POST', $cancelPath($case['seat']), 200, $member);
        $assert($case['cancel']['cancellation'] === $read['cancellation'], 'Recovery changed cancellation snapshot.');
        $assert(('0.00' === $expectedRefund ? 'no_refund' : 'refunded') === $read['financial']['status'], 'API does not reflect completed financial result.');
        $assert(('0.00' === $expectedRefund ? [] : [12345]) === array_column($read['refunds'], 'amountMinor'), 'API refund share differs from gateway.');
        $final = $request('GET', $statusPath($case['group']), 200, $rep);
        $assert(('0.00' === $expectedRefund ? 0 : 12345) === $final['payment']['refundedAmountMinor'] && 0 === $final['payment']['pendingRefundAmountMinor'], 'Payment API refund totals differ from gateway.');
        echo 'PASS gateway final '.$label.' charged='.$external['amount']['value'].' refunded='.$expectedRefund.' RUB; API='.$read['financial']['status']."\n";
    }
    echo "PASS refund timeout_commit: uncertain -> fresh executor -> succeeded, unchanged keys/bodies, exactly two gateway refunds\n";
    $summary = $gateway('GET', '/_admin/summary');
    $assert(4 === $summary['payments_total'] && 2 === $summary['refunds_total'] && [] === $summary['multiple_charges'], 'Unexpected gateway summary.');
    ksort($statuses);
    echo 'PASS HTTP requests='.$requests.' statuses='.json_encode($statuses, JSON_THROW_ON_ERROR)."; real Payment + provided test gateway over HTTP; no response mocks\n";
} finally {
    $chaos(['timeout_rate' => 0]);
    foreach ($tokens as $token) {
        $request('DELETE', '/api/v1/auth/session', 204, $token);
    }
    $kernel->shutdown();
    echo "CLEANED sessions; runner removes this isolated project's containers/network/volumes\n";
}

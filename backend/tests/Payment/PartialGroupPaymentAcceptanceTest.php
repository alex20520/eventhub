<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Notification\DeliverEmail;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[TestDox('Совместная оплата и частичная отмена на выданном шлюзе')]
final class PartialGroupPaymentAcceptanceTest extends KernelTestCase
{
    use RegistrationFixtures;

    private HttpClientInterface $http;
    private DeliverEmail $mailer;
    private string $payer;
    private string $member;
    private string $payerEmail;
    private string $memberEmail;
    private string $survivorEmail;
    private string $payerId;
    private string $memberId;
    private int $requests = 0;
    /** @var list<string> */
    private array $tokens = [];

    #[TestDox('Старое и новое предложения, порядок списаний/webhook, гонка, сбои и полный отказ от мест')]
    public function testPartialGroupPaymentAcceptanceMatrix(): void
    {
        if ('1' !== getenv('PARTIAL_GROUP_PAYMENT_ACCEPTANCE')) {
            self::markTestSkipped('Запускать scripts/run-partial-group-payment-acceptance.sh на пустом изолированном стенде.');
        }
        self::bootKernel(['debug' => false]);
        $this->db = self::getContainer()->get(Connection::class);
        $this->mailer = self::getContainer()->get(DeliverEmail::class);
        $this->http = HttpClient::create(['timeout' => 10, 'max_redirects' => 0]);
        self::assertSame('http://gateway:8080', $_SERVER['PAYMENT_GATEWAY_URL'] ?? $_ENV['PAYMENT_GATEWAY_URL'] ?? null);
        foreach (['identity_user', 'registration', 'event_content', 'payment', 'refund', 'payment_webhook'] as $table) {
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM '.$table), 'Нужна пустая изолированная БД: '.$table);
        }
        $state = $this->gateway('GET', '/_admin/state');
        self::assertSame([], $state['payments']);
        self::assertSame([], $state['refunds']);
        $run = 'partial-25-'.bin2hex(random_bytes(5));
        $this->payerEmail = $run.'-payer@example.test';
        $this->memberEmail = $run.'-member@example.test';
        $this->survivorEmail = $run.'-survivor@example.test';
        $cases = [];

        try {
            $this->payer = $this->login($this->payerEmail);
            $this->member = $this->login($this->memberEmail);
            $this->payerId = (string) $this->db->fetchOne('SELECT id::text FROM identity_user WHERE normalized_email = ?', [$this->payerEmail]);
            $this->memberId = (string) $this->db->fetchOne('SELECT id::text FROM identity_user WHERE normalized_email = ?', [$this->memberEmail]);
            self::assertNotSame($this->payerId, $this->memberId);
            foreach (self::scenarios() as $label => $scenario) {
                $case = $this->prepare($run.'-'.$label, $scenario);
                $events = [];
                foreach ($scenario['capture'] as $name) {
                    if (($scenario['capture_after_accounting'] ?? false) && 'old' === $name) {
                        $this->deliver($events['new']);
                        $this->command('app:payment:apply');
                        self::assertSame([$case['new']['paymentId']], $this->db->fetchFirstColumn('SELECT id::text FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL', [$case['group']]));
                        self::assertCount(2, $this->confirmationJobs($case['group']));
                    }
                    if ([] !== $events) {
                        usleep(2000);
                    }
                    $events[$name] = $this->capture($case[$name]['gateway']);
                }
                if (2 === count($events)) {
                    [$first, $second] = $scenario['capture'];
                    self::assertLessThan(
                        new \DateTimeImmutable($events[$second]['object']['captured_at']),
                        new \DateTimeImmutable($events[$first]['object']['captured_at']),
                        'Проверяем фактический порядок списаний, а не только порядок HTTP-запросов.',
                    );
                }
                $case['events'] = $events;
                $case['scenario'] = $scenario;
                if ($scenario['capture_after_accounting'] ?? false) {
                    $this->deliver($events['old']);
                } elseif ($scenario['late'] ?? false) {
                    $this->deliver($events['new']);
                    $this->command('app:payment:apply', 1);
                    $this->assertAwaitingWinner($case);
                    self::assertSame('succeeded', $this->db->fetchOne('SELECT status FROM payment WHERE id = ?', [$case['old']['paymentId']]));
                    self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment_webhook WHERE gateway_payment_id = ?', [$case['old']['gateway']]));
                    $this->deliver($events['old']);
                } elseif ($scenario['get_failure'] ?? false) {
                    $this->chaos(['error_rate' => 1]);
                    try {
                        $this->deliver($events['new']);
                        $this->command('app:payment:apply', 1);
                        $this->assertAwaitingWinner($case);
                    } finally {
                        $this->chaos(['error_rate' => 0]);
                    }
                    $this->deliver($events['old']);
                } elseif ($scenario['race'] ?? false) {
                    $this->deliverTogether(array_map(static fn (string $name): array => $events[$name], $scenario['notice']));
                    $this->raceApplyWorkers($case['event']);
                } else {
                    foreach ($scenario['notice'] as $name) {
                        $this->deliver($events[$name]);
                    }
                }
                $this->command('app:payment:apply');
                $this->assertRefundIntents($case);
                $identity = $this->refundIdentity($case['group']);
                if ($scenario['timeout'] ?? false) {
                    $this->chaos(['timeout_rate' => 1, 'timeout_commit_rate' => 1]);
                    try {
                        $this->command('app:payment:refund');
                        self::assertSame(count($identity), (int) $this->db->fetchOne("SELECT count(*) FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?) AND status = 'uncertain'", [$case['group']]));
                        $this->assertGatewayRefundCount($case, count($identity));
                    } finally {
                        $this->chaos(['timeout_rate' => 0]);
                    }
                }
                $this->command('app:payment:refund');
                self::assertSame($identity, $this->refundIdentity($case['group']), 'Восстановление возврата сохраняет ключ и точное тело.');
                $this->assertFinal($case);
                $before = $this->businessSnapshot($case);
                foreach ($events as $event) {
                    $this->deliver($event, true);
                }
                $this->command('app:payment:apply');
                $this->command('app:payment:refund');
                self::assertSame($before, $this->businessSnapshot($case), 'Дубли не меняют места, деньги и задания.');
                $cases[$label] = $case;
                fwrite(STDOUT, sprintf("PASS %s captured=%s notices=%s retained=%d confirmed=%d refunds=%d\n", $label, implode(',', $scenario['capture']), implode(',', $scenario['notice']), ($scenario['all'] ?? false) ? 0 : 10000, ($scenario['all'] ?? false) ? 0 : 1, count($identity)));
            }

            // Шлюз сам доставляет те же события по HTTP через 30 секунд; ручная
            // доставка его outbox выше позволяет проверить оба порядка без подмены денег.
            $before = array_map(fn (array $case): array => $this->businessSnapshot($case), $cases);
            $this->waitForGatewayCallbacks();
            $this->command('app:payment:apply');
            $this->command('app:payment:refund');
            self::assertSame($before, array_map(fn (array $case): array => $this->businessSnapshot($case), $cases));
            foreach ($cases as $case) {
                $this->assertFinal($case);
            }
            $this->assertMailpit($cases);
            $summary = $this->gateway('GET', '/_admin/summary');
            self::assertSame([], $summary['multiple_charges']);
            self::assertSame(2 * count($cases), $summary['payments_total']);
            self::assertSame((int) $this->db->fetchOne('SELECT count(*) FROM refund'), $summary['refunds_total']);
            self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM payment_webhook WHERE processing_status = 'received'"));
            fwrite(STDOUT, sprintf("PARTIAL_GROUP_PAYMENT_ACCEPTANCE_OK scenarios=%d requests=%d payments=%d refunds=%d multiple_charges=0\n", count($cases), $this->requests, $summary['payments_total'], $summary['refunds_total']));
        } finally {
            $this->chaos(['error_rate' => 0, 'timeout_rate' => 0]);
            foreach ($this->tokens as $token) {
                $this->request('DELETE', '/api/v1/auth/session', 204, $token);
            }
        }
    }

    /** @return array<string, array<string, mixed>> */
    private static function scenarios(): array
    {
        return [
            'old_only' => ['capture' => ['old'], 'notice' => ['old']],
            'new_only' => ['capture' => ['new'], 'notice' => ['new']],
            'old_first_forward' => ['capture' => ['old', 'new'], 'notice' => ['old', 'new']],
            'old_first_reverse' => ['capture' => ['old', 'new'], 'notice' => ['new', 'old']],
            'new_first_forward' => ['capture' => ['new', 'old'], 'notice' => ['new', 'old']],
            'new_first_reverse' => ['capture' => ['new', 'old'], 'notice' => ['old', 'new']],
            'race_old_first' => ['capture' => ['old', 'new'], 'notice' => ['new', 'old'], 'race' => true],
            'race_new_first' => ['capture' => ['new', 'old'], 'notice' => ['old', 'new'], 'race' => true],
            'unavailable_get' => ['capture' => ['old', 'new'], 'notice' => ['new', 'old'], 'get_failure' => true],
            'timeout_commit' => ['capture' => ['old', 'new'], 'notice' => ['new', 'old'], 'timeout' => true],
            'late_old_webhook' => ['capture' => ['old', 'new'], 'notice' => ['new', 'old'], 'late' => true],
            'late_old_capture' => ['capture' => ['new', 'old'], 'notice' => ['new', 'old'], 'capture_after_accounting' => true],
            'all_old_only' => ['capture' => ['old'], 'notice' => ['old'], 'all' => true],
            'all_new_only' => ['capture' => ['new'], 'notice' => ['new'], 'all' => true],
            'all_old_first' => ['capture' => ['old', 'new'], 'notice' => ['new', 'old'], 'all' => true],
            'all_new_first' => ['capture' => ['new', 'old'], 'notice' => ['old', 'new'], 'all' => true],
        ];
    }

    /** @param array<string, mixed> $scenario
     *  @return array<string, mixed>
     */
    private function prepare(string $event, array $scenario): array
    {
        // Сценарии независимы; очищаем только собственные buckets тестового автора и источника.
        self::getContainer()->get('limiter.registrations_author')->create($this->payerId)->reset();
        self::getContainer()->get('limiter.registrations_source')->create('127.0.0.1')->reset();
        $this->seedEvent($event, ['title' => $event, 'capacity' => 2, 'startsAt' => (new \DateTimeImmutable('+2 hours'))->format(DATE_ATOM), 'priceAmountMinor' => 10000, 'priceCurrency' => 'RUB']);
        $created = $this->request('POST', '/api/v1/registrations', 201, $this->payer, ['json' => ['eventId' => $event, 'participants' => [
            ['name' => 'Отменяющий коллега', 'email' => $this->memberEmail],
            ['name' => 'Остающийся коллега', 'email' => $this->survivorEmail],
        ]]]);
        $group = $created['groupId'];
        [$seat, $other] = array_column($created['seats'], 'registrationId');
        $initial = $this->groupStatus($group);
        $hold = $initial['holdExpiresAt'];
        self::assertSame(20000, $initial['amountMinor']);
        self::assertNotNull($hold);
        if ($scenario['timeout'] ?? false) {
            $this->chaos(['timeout_rate' => 1, 'timeout_commit_rate' => 1]);
        }
        try {
            $old = $this->offer($group, 1, ($scenario['timeout'] ?? false) ? 202 : 201, 'old-'.$group);
        } finally {
            $this->chaos(['timeout_rate' => 0]);
        }
        $oldIdentity = $this->attemptIdentity($old['paymentId']);
        if ($scenario['timeout'] ?? false) {
            self::assertSame('uncertain', $old['status']);
            self::assertNull($old['redirectUrl']);
            self::assertNull($oldIdentity['gateway_payment_id']);
            $external = array_filter($this->gateway('GET', '/_admin/state')['payments'], static fn (array $p): bool => $p['metadata']['order_id'] === $group);
            self::assertCount(1, $external, 'timeout_commit создал одну оплату до потери ответа.');
        }
        $cancel = $this->request('POST', '/api/v1/registrations/'.$seat.'/cancellation', 200, $this->member);
        self::assertSame($this->memberId, $cancel['cancellation']['actorId']);
        self::assertSame('cancelled', $cancel['cancellation']['status']);
        self::assertSame('awaiting_reconciliation', $cancel['financial']['status']);
        $current = $this->groupStatus($group);
        self::assertSame(10000, $current['amountMinor']);
        self::assertSame(2, $current['paymentVersion']);
        self::assertSame($hold, $current['holdExpiresAt']);
        self::assertNull($current['offer']);
        $stale = $this->offer($group, 1, 200, 'old-'.$group);
        self::assertSame($old['paymentId'], $stale['paymentId']);
        self::assertNull($stale['redirectUrl']);
        $this->offer($group, 1, 409, 'stale-'.$group);
        if ($scenario['get_failure'] ?? false) {
            $this->chaos(['error_rate' => 1]);
            try {
                $waiting = $this->offer($group, 2, 200, 'waiting-'.$group);
                self::assertSame($old['paymentId'], $waiting['paymentId']);
                self::assertNull($waiting['redirectUrl']);
                self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$group]));
                self::assertNull($this->groupStatus($group)['offer']);
                self::assertSame(10000, $this->groupStatus($group)['amountMinor']);
            } finally {
                $this->chaos(['error_rate' => 0]);
            }
        }
        $new = $this->offer($group, 2, 201, 'new-'.$group);
        self::assertSame(10000, $new['amountMinor']);
        self::assertSame($hold, $new['holdExpiresAt']);
        self::assertSame($new['paymentId'], $this->offer($group, 2, 200, 'repeat-'.$group)['paymentId']);
        $old['gateway'] = $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$old['paymentId']]);
        $new['gateway'] = $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$new['paymentId']]);
        foreach ([$old, $new] as $payment) {
            self::assertSame(200, $this->http->request('GET', 'http://gateway:8080/pay/'.$payment['gateway'])->getStatusCode());
        }
        $identity = $this->attemptIdentity($old['paymentId']);
        self::assertSame($oldIdentity['idempotency_key'], $identity['idempotency_key']);
        self::assertSame($oldIdentity['body'], $identity['body']);
        $offered = $this->groupStatus($group)['offer'];
        self::assertSame($new['paymentId'], $offered['paymentId']);
        self::assertStringEndsWith('/pay/'.$new['gateway'], $offered['redirectUrl']);
        if ($scenario['all'] ?? false) {
            $this->request('POST', '/api/v1/registrations/'.$other.'/cancellation', 200, $this->payer);
            self::assertSame(0, $this->groupStatus($group)['amountMinor']);
            self::assertSame(3, $this->groupStatus($group)['paymentVersion']);
            self::assertNull($this->groupStatus($group)['offer']);
            $this->offer($group, 3, 409, 'all-'.$group);
        }
        $snapshots = $this->attemptSnapshots($group);

        return compact('event', 'group', 'seat', 'other', 'hold', 'old', 'new', 'cancel', 'snapshots');
    }

    /** @return array<string, mixed> */
    private function capture(string $gatewayId): array
    {
        $payment = $this->gateway('POST', '/v1/test/payments/'.$gatewayId.'/succeed');
        self::assertTrue($payment['test']);
        self::assertTrue($payment['paid']);
        $state = $this->gateway('GET', '/_admin/state');
        foreach ($state['outbox'] as $job) {
            if ('payment.succeeded' === $job['event']['event'] && $gatewayId === $job['event']['object']['id']) {
                self::assertSame($payment, $job['event']['object']);

                return $job['event'];
            }
        }
        self::fail('Событие настоящего списания не найдено в outbox шлюза.');
    }

    /** @param array<string, mixed> $event
     *  @return array<string, mixed>
     */
    private function notificationOptions(array $event): array
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return ['body' => $body, 'headers' => [
            'Content-Type' => 'application/json', 'X-Gateway-Event-Id' => $event['id'],
            'X-Gateway-Signature' => 'sha256='.hash_hmac('sha256', $body, $_ENV['PAYMENT_GATEWAY_SECRET']),
        ]];
    }

    /** @param array<string, mixed> $event */
    private function deliver(array $event, bool $duplicate = false): void
    {
        $result = $this->request('POST', '/_internal/payment/notifications', 202, options: $this->notificationOptions($event));
        self::assertSame($duplicate, $result['duplicate']);
    }

    /** @param list<array<string, mixed>> $events */
    private function deliverTogether(array $events): void
    {
        $responses = [];
        foreach ([...$events, ...$events] as $event) {
            $responses[] = $this->http->request('POST', 'http://127.0.0.1:8000/_internal/payment/notifications', $this->notificationOptions($event));
        }
        foreach ($responses as $response) {
            self::assertSame(202, $response->getStatusCode());
            ++$this->requests;
        }
    }

    private function raceApplyWorkers(string $event): void
    {
        $processes = [];
        $inputs = [];
        $this->db->beginTransaction();
        $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$event]);
        try {
            foreach ([1, 2] as $index) {
                $inputs[] = $input = new InputStream();
                $processes[] = $process = new Process([PHP_BINARY, 'tests/Fixtures/payment-apply-race.php'], dirname(__DIR__, 2), ['PAYMENT_RACE_NAME' => 'partial-25-race-'.$index], $input, 30);
                $process->start();
            }
            foreach ($processes as $process) {
                self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'READY')), $process->getErrorOutput());
            }
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }
            $deadline = hrtime(true) + 10_000_000_000;
            do {
                foreach ($processes as $process) {
                    $process->isRunning();
                }
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name IN ('partial-25-race-1', 'partial-25-race-2') AND wait_event_type = 'Lock'");
                if (2 === $waiting) {
                    break;
                }
                usleep(20_000);
            } while (hrtime(true) < $deadline);
            self::assertSame(2, $waiting, 'Оба независимых воркера должны ждать общей блокировки события: '.implode(' | ', array_map(static fn (Process $process): string => $process->getOutput().' '.$process->getErrorOutput(), $processes)));
            $this->db->commit();
            // Читаем вывод обоих процессов, пока любой из них может удерживать блокировку.
            do {
                $active = false;
                foreach ($processes as $process) {
                    $process->checkTimeout();
                    if ($process->isRunning()) {
                        $active = true;
                    }
                }
                if ($active) {
                    usleep(20_000);
                }
            } while ($active);
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                self::assertStringContainsString('OK:0', $process->getOutput());
                self::assertStringNotContainsString('failed 1', $process->getOutput());
            }
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    /** @param array<string, mixed> $case */
    private function assertAwaitingWinner(array $case): void
    {
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL', [$case['group']]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id IN (SELECT id FROM payment WHERE group_id = ?)', [$case['group']]));
        self::assertSame([], $this->confirmationJobs($case['group']));
        $status = $this->groupStatus($case['group']);
        self::assertNull($status['offer']);
        $seats = array_column($status['seats'], 'status', 'registrationId');
        self::assertSame('cancelled', $seats[$case['seat']]);
        self::assertSame('pending_payment', $seats[$case['other']]);
    }

    /** @param array<string, mixed> $case */
    private function assertRefundIntents(array $case): void
    {
        $winner = $case['scenario']['capture'][0];
        $all = $case['scenario']['all'] ?? false;
        $expected = [];
        foreach ($case['scenario']['capture'] as $name) {
            if ($name !== $winner) {
                $expected[] = [$case[$name]['paymentId'], 'payment', $case[$name]['amountMinor']];
            } elseif ('old' === $name) {
                $expected[] = [$case[$name]['paymentId'], 'seat', 10000];
                if ($all) {
                    $expected[] = [$case[$name]['paymentId'], 'seat', 10000];
                }
            } elseif ($all) {
                $expected[] = [$case[$name]['paymentId'], 'seat', 10000];
            }
        }
        $actual = [];
        foreach ($this->db->fetchAllAssociative("SELECT r.*, convert_from(r.request_body, 'UTF8') AS body, p.gateway_payment_id FROM refund r JOIN payment p ON p.id = r.payment_id WHERE p.group_id = ?", [$case['group']]) as $refund) {
            $actual[] = [$refund['payment_id'], $refund['scope'], (int) $refund['amount_minor']];
            $body = json_decode($refund['body'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($refund['gateway_payment_id'], $body['payment_id']);
            self::assertSame('RUB', $body['amount']['currency']);
            self::assertSame((int) $refund['amount_minor'], $this->minor($body['amount']['value']));
            self::assertArrayNotHasKey('recipient', $body);
            self::assertArrayNotHasKey('recipient_id', $body);
        }
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual, 'Полный возврат избыточной оплаты исключает отдельные доли.');
        self::assertSame($this->payerId, $this->db->fetchOne('SELECT created_by::text FROM registration_group WHERE id = ?', [$case['group']]));
    }

    /** @param array<string, mixed> $case */
    private function assertFinal(array $case): void
    {
        $all = $case['scenario']['all'] ?? false;
        $winner = $case['scenario']['capture'][0];
        self::assertSame([$case[$winner]['paymentId']], $this->db->fetchFirstColumn('SELECT id::text FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL', [$case['group']]));
        $status = $this->groupStatus($case['group']);
        self::assertSame($case['hold'], $status['holdExpiresAt']);
        self::assertSame($all ? 0 : 10000, $status['amountMinor']);
        self::assertNull($status['offer']);
        self::assertSame($case[$winner]['paymentId'], $status['payment']['paymentId']);
        self::assertSame($case[$winner]['amountMinor'] - ($all ? 0 : 10000), $status['payment']['refundedAmountMinor']);
        self::assertSame(0, $status['payment']['pendingRefundAmountMinor']);
        $seats = array_column($status['seats'], 'status', 'registrationId');
        self::assertSame('cancelled', $seats[$case['seat']]);
        self::assertSame($all ? 'cancelled' : 'confirmed', $seats[$case['other']]);
        self::assertSame($all ? 0 : 1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE group_id = ?) AND to_status = 'confirmed'", [$case['group']]));
        self::assertCount($all ? 0 : 2, $this->confirmationJobs($case['group']));
        self::assertSame($case['snapshots'], $this->attemptSnapshots($case['group']));
        $retained = 0;
        foreach (['old', 'new'] as $name) {
            $payment = $case[$name];
            $external = $this->gateway('GET', '/v1/payments/'.$payment['gateway']);
            self::assertSame($payment['amountMinor'], $this->minor($external['amount']['value']));
            self::assertSame('RUB', $external['amount']['currency']);
            $captured = in_array($name, $case['scenario']['capture'], true);
            self::assertSame($captured ? 'succeeded' : 'pending', $external['status']);
            $charged = $captured ? $payment['amountMinor'] : 0;
            $expectedRefund = !$captured ? 0 : ($name === $winner ? $charged - ($all ? 0 : 10000) : $charged);
            $refunded = $this->minor($external['refunded_amount']['value']);
            self::assertSame($expectedRefund, $refunded);
            self::assertLessThanOrEqual($charged, $refunded);
            self::assertSame($refunded, (int) $this->db->fetchOne("SELECT COALESCE(sum(amount_minor), 0) FROM refund WHERE payment_id = ? AND status = 'succeeded'", [$payment['paymentId']]));
            self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM refund WHERE payment_id = ? AND status <> 'succeeded'", [$payment['paymentId']]));
            if ($captured) {
                self::assertEquals(new \DateTimeImmutable($case['events'][$name]['object']['captured_at']), new \DateTimeImmutable((string) $this->db->fetchOne('SELECT captured_at FROM payment WHERE id = ?', [$payment['paymentId']])));
            }
            $retained += $charged - $refunded;
        }
        self::assertSame($all ? 0 : 10000, $retained);
        $this->assertGatewayRefundCount($case, count($this->refundIdentity($case['group'])));
        $repeat = $this->request('POST', '/api/v1/registrations/'.$case['seat'].'/cancellation', 200, $this->member);
        self::assertSame($case['cancel']['cancellation'], $repeat['cancellation']);
    }

    /** @param array<string, mixed> $case */
    private function assertGatewayRefundCount(array $case, int $count): void
    {
        $refunds = array_filter($this->gateway('GET', '/_admin/state')['refunds'], static fn (array $r): bool => in_array($r['payment_id'], [$case['old']['gateway'], $case['new']['gateway']], true));
        self::assertCount($count, $refunds);
    }

    private function waitForGatewayCallbacks(): void
    {
        $deadline = hrtime(true) + 45_000_000_000;
        do {
            $state = $this->gateway('GET', '/_admin/state');
            if ([] === $state['outbox']) {
                break;
            }
            self::assertLessThan($deadline, hrtime(true), 'Шлюз не доставил собственный outbox за отведённое время.');
            usleep(100_000);
        } while (true);
        $successes = array_filter($state['deliveries'], static fn (array $d): bool => $d['ok']);
        self::assertCount((int) $this->db->fetchOne('SELECT count(*) FROM payment_webhook'), $successes, 'Каждое событие доставлено самим шлюзом с настоящей подписью.');
    }

    /** @param array<string, array<string, mixed>> $cases */
    private function assertMailpit(array $cases): void
    {
        for ($index = 0; $index < 100 && $this->mailer->deliverNext(); ++$index) {
        }
        $list = $this->http->request('GET', 'http://mailpit:8025/api/v1/messages?limit=100')->toArray();
        $mails = [];
        foreach ($list['messages'] as $message) {
            if (in_array($message['Subject'], ['Ваше место подтверждено', 'Оплата заявки подтверждена'], true)) {
                $mails[] = $this->http->request('GET', 'http://mailpit:8025/api/v1/message/'.$message['ID'])->toArray();
            }
        }
        foreach ($cases as $case) {
            $confirmation = array_values(array_filter($mails, static fn (array $m): bool => in_array('Мероприятие: '.$case['event'], preg_split('/\R/u', $m['Text']), true)));
            $expected = ($case['scenario']['all'] ?? false) ? [] : [
                ['Ваше место подтверждено', [$this->survivorEmail]],
                ['Оплата заявки подтверждена', [$this->payerEmail]],
            ];
            $actual = array_map(static fn (array $mail): array => [$mail['Subject'], array_column($mail['To'], 'Address')], $confirmation);
            sort($expected);
            sort($actual);
            self::assertSame($expected, $actual, 'Нужны одно подтверждение участнику и одна сводка представителю, при полной отмене — ни одного письма.');
            foreach ($confirmation as $mail) {
                self::assertStringContainsString('Остающийся коллега', $mail['Text']);
                self::assertStringNotContainsString('Отменяющий коллега', $mail['Text']);
            }
        }
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM email_delivery WHERE template IN ('registration_confirmed', 'registration_group_summary') AND status <> 'sent'"));
        fwrite(STDOUT, 'PASS Mailpit confirmations='.count($mails)."; отменённым участникам подтверждения не отправлены\n");
    }

    private function login(string $email): string
    {
        $this->request('POST', '/api/v1/auth/email-codes', 202, options: ['json' => ['email' => $email]]);
        $deadline = hrtime(true) + 10_000_000_000;
        while (!$this->mailer->deliverNext()) {
            self::assertLessThan($deadline, hrtime(true), 'Письмо входа не отправлено за отведённое время.');
            usleep(50_000);
        }
        $list = $this->http->request('GET', 'http://mailpit:8025/api/v1/messages?limit=100')->toArray();
        foreach ($list['messages'] as $message) {
            if ($email === ($message['To'][0]['Address'] ?? null) && 'EventHub login code' === $message['Subject']) {
                $mail = $this->http->request('GET', 'http://mailpit:8025/api/v1/message/'.$message['ID'])->toArray();
                self::assertSame(1, preg_match('/code is: ([0-9]{6})/', $mail['Text'], $match));
                $body = $this->request('POST', '/api/v1/auth/sessions', 201, options: ['json' => ['email' => $email, 'code' => $match[1]]]);
                $this->tokens[] = $body['token'];

                return $body['token'];
            }
        }
        self::fail('В Mailpit нет настоящего письма входа.');
    }

    /** @return array<string, mixed> */
    private function groupStatus(string $group): array
    {
        return $this->request('GET', '/api/v1/registration-groups/'.$group.'/payment-status', 200, $this->payer);
    }

    /** @return array<string, mixed> */
    private function offer(string $group, int $version, int $expected, string $key): array
    {
        return $this->request('POST', '/api/v1/registration-groups/'.$group.'/payments', $expected, $this->payer, ['json' => ['paymentVersion' => $version], 'headers' => ['Idempotency-Key' => $key]]);
    }

    /** @param array<string, mixed> $options
     *  @return array<string, mixed>
     */
    private function request(string $method, string $path, int $expected, ?string $token = null, array $options = []): array
    {
        if (null !== $token) {
            $options['auth_bearer'] = $token;
        }
        $response = $this->http->request($method, 'http://127.0.0.1:8000'.$path, $options);
        self::assertSame($expected, $response->getStatusCode(), $method.' '.$path);
        self::assertArrayNotHasKey('location', $response->getHeaders(false));
        ++$this->requests;
        $raw = $response->getContent(false);

        return '' === $raw ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $options
     *  @return array<string, mixed>
     */
    private function gateway(string $method, string $path, array $options = []): array
    {
        $options['auth_basic'] = [$_ENV['PAYMENT_GATEWAY_SHOP_ID'], $_ENV['PAYMENT_GATEWAY_SECRET']];
        $response = $this->http->request($method, 'http://gateway:8080'.$path, $options);
        self::assertSame(200, $response->getStatusCode(), 'Gateway '.$method.' '.$path);

        return $response->toArray();
    }

    /** @param array<string, int> $patch */
    private function chaos(array $patch): void
    {
        $this->gateway('PUT', '/_admin/chaos', ['json' => $patch]);
    }

    private function command(string $name, int $limit = 100): void
    {
        $process = new Process([PHP_BINARY, 'bin/console', $name, '--once', '--limit='.$limit, '--no-ansi'], dirname(__DIR__, 2), timeout: 60);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $name.': '.$process->getOutput());
        self::assertSame('', trim($process->getErrorOutput()), $name);
    }

    /** @return array<string, mixed> */
    private function attemptIdentity(string $id): array
    {
        $row = $this->db->fetchAssociative("SELECT idempotency_key, encode(request_body, 'hex') AS body, gateway_payment_id FROM payment WHERE id = ?", [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function attemptSnapshots(string $group): array
    {
        return $this->db->fetchAllAssociative("SELECT p.id::text, p.payment_version, p.attempt_number, p.amount_minor, p.hold_expires_at::text, p.idempotency_key, encode(p.request_body, 'hex') AS body, b.registration_id::text, b.price_amount_minor AS share FROM payment p JOIN payment_breakdown b ON b.payment_id = p.id WHERE p.group_id = ? ORDER BY p.attempt_number, b.registration_id", [$group]);
    }

    /** @return list<array<string, mixed>> */
    private function refundIdentity(string $group): array
    {
        return $this->db->fetchAllAssociative("SELECT r.id::text, r.idempotency_key, encode(r.request_body, 'hex') AS body FROM refund r JOIN payment p ON p.id = r.payment_id WHERE p.group_id = ? ORDER BY r.id", [$group]);
    }

    /** @return list<array<string, mixed>> */
    private function confirmationJobs(string $group): array
    {
        return $this->db->fetchAllAssociative("SELECT deduplication_key, recipient_email, template FROM email_delivery WHERE deduplication_key = 'registration-group:' || CAST(? AS text) || ':summary' OR deduplication_key IN (SELECT 'registration:' || id || ':confirmed' FROM registration WHERE group_id = ?) ORDER BY deduplication_key", [$group, $group]);
    }

    /** @param array<string, mixed> $case
     *  @return array<string, mixed>
     */
    private function businessSnapshot(array $case): array
    {
        return [
            'payments' => $this->db->fetchAllAssociative('SELECT id::text, status, captured_at::text, accounted_at::text FROM payment WHERE group_id = ? ORDER BY id', [$case['group']]),
            'refunds' => $this->db->fetchAllAssociative('SELECT r.id::text, r.status, r.amount_minor, r.gateway_refund_id FROM refund r JOIN payment p ON p.id = r.payment_id WHERE p.group_id = ? ORDER BY r.id', [$case['group']]),
            'seats' => $this->db->fetchAllAssociative('SELECT id::text, status, hold_expires_at::text, cancelled_at::text, confirmed_at::text FROM registration WHERE group_id = ? ORDER BY id', [$case['group']]),
            'jobs' => $this->confirmationJobs($case['group']),
        ];
    }

    private function minor(string $amount): int
    {
        self::assertMatchesRegularExpression('/^\d+\.\d{2}$/', $amount);
        [$major, $minor] = explode('.', $amount);

        return (int) $major * 100 + (int) $minor;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Notification\DeliverEmail;
use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
use App\Payment\RefundScope;
use App\Payment\ReserveRefundIntent;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Задача 2.4: письмо «Оплата возвращена» после подтверждённого автоматического
 * возврата. Сценарии идут через подписанное уведомление и реальные worker-команды.
 */
#[TestDox('Письмо с извинением после подтверждённого автоматического возврата')]
final class AutomaticRefundEmailTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string APPLY_COMMAND = 'app:payment:apply';
    private const string REFUND_COMMAND = 'app:payment:refund';
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';
    private const string SUBJECT = 'Оплата возвращена';
    private const int SEAT_PRICE = 9900;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];
    /** @var list<string> */
    private array $notificationIds = [];
    /** @var list<string> */
    private array $refundIds = [];
    private string $postOutcome = 'succeeded';
    private string $getOutcome = 'succeeded';
    /** @var array<string, mixed> */
    private array $gatewayRefund = [];
    private string $externalRefundId = '';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Один kernel: принятое уведомление, worker и применение видят друг друга.
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->eventIds = [];
        $this->userIds = [];
        $this->notificationIds = [];
        $this->refundIds = [];
        $this->postOutcome = 'succeeded';
        $this->getOutcome = 'succeeded';
        $this->gatewayRefund = [];
        $this->externalRefundId = '';
        $this->installGateway();
    }

    protected function tearDown(): void
    {
        if ([] !== $this->refundIds) {
            $this->db->executeStatement(
                'DELETE FROM email_delivery WHERE deduplication_key IN (?)',
                [$this->refundKeys()],
                [\Doctrine\DBAL\ArrayParameterType::STRING],
            );
        }
        foreach ($this->eventIds as $eventId) {
            $groups = 'SELECT id FROM registration_group WHERE event_id = ?';
            $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
        }
        if ([] !== $this->notificationIds) {
            $this->db->executeStatement(
                'DELETE FROM payment_webhook WHERE gateway_event_id IN (?)',
                [$this->notificationIds],
                [\Doctrine\DBAL\ArrayParameterType::STRING],
            );
        }
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Подтверждённый исполнителем возврат ставит одно письмо, а последующий и повторный webhook — нет')]
    public function testSettledRefundQueuesOneLetterForTheRepresentative(): void
    {
        [$groupId, $paymentId, $gatewayPaymentId, $refundId, $representative] = $this->capturedPaymentWithRefund();

        $this->runRefundWorker();

        self::assertSame('succeeded', $this->refundRow($refundId)['status']);
        $jobs = $this->refundJobs($paymentId);
        self::assertCount(1, $jobs, 'Подтверждённый возврат ставит ровно одну задачу письма');
        $job = $jobs[0];
        self::assertSame('payment_refunded', $job['template']);
        self::assertSame($representative, $job['recipient_email'], 'Письмо получает исходный плательщик заявки');
        self::assertNotSame($this->seatEmail(0), $job['recipient_email'], 'Участник места письмо о возврате не получает');
        $payload = $this->payload($job);
        self::assertSame($refundId, $payload['refund_id']);
        self::assertSame($this->eventIds[0], $payload['event_id']);
        self::assertSame('Митап', $payload['event_title']);
        self::assertSame('2030-05-04T15:30:00+03:00', $payload['starts_at']);
        self::assertSame('Europe/Moscow', $payload['timezone']);
        self::assertSame('99.00', $payload['amount'], 'Сумма берётся из сохранённой операции возврата');
        self::assertSame('RUB', $payload['currency']);

        $this->assertLetterSaysApologyAndReturnsTheSavedAmount($paymentId);

        $body = $this->refundNotification($this->externalRefundId, $gatewayPaymentId);
        $this->deliver($body);
        [$exitCode, $output] = $this->runApply();

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('refund_already_succeeded', $output, 'Результат после исполнителя распознан как повтор');
        self::assertCount(1, $this->refundJobs($paymentId), 'Webhook после исполнителя не ставит вторую задачу');

        $receipt = $this->deliver($body);
        [$duplicateExit, $duplicateOutput] = $this->runApply();

        self::assertSame(0, $duplicateExit, $duplicateOutput);
        self::assertTrue($receipt['duplicate'] ?? false, 'Точный повтор уведомления не принимается дважды');
        self::assertCount(1, $this->refundJobs($paymentId), 'Повтор уведомления не ставит вторую задачу');
        self::assertSame(['expired'], array_column($this->seatSnapshot($groupId), 'status'), 'Возврат не меняет места');
    }

    #[TestDox('Ожидание, неизвестный внешний ID и противоречащий документ письма не ставят')]
    public function testUnconfirmedRefundResultsDoNotQueueTheLetter(): void
    {
        [, $paymentId, $gatewayPaymentId, $refundId] = $this->capturedPaymentWithRefund();

        $this->postOutcome = 'timeout';
        $this->runRefundWorker();
        self::assertSame('uncertain', $this->refundRow($refundId)['status']);
        self::assertCount(0, $this->refundJobs($paymentId), 'Неопределённый возврат не ставит письмо');

        $this->postOutcome = 'succeeded';
        $this->getOutcome = 'unavailable';
        $this->runRefundWorker();
        self::assertSame('uncertain', $this->refundRow($refundId)['status']);
        self::assertSame($this->externalRefundId, $this->refundRow($refundId)['gateway_refund_id']);
        self::assertCount(0, $this->refundJobs($paymentId), 'Ожидание чтения не ставит письмо');

        $this->getOutcome = 'succeeded';
        $this->deliver($this->refundNotification($this->externalRefundId, $gatewayPaymentId, '50.00'));
        [$conflictExit, $conflictOutput] = $this->runApply();

        self::assertSame(0, $conflictExit, $conflictOutput);
        self::assertStringContainsString('refund_document_conflict_refund_amount', $conflictOutput);
        self::assertSame('uncertain', $this->refundRow($refundId)['status']);
        self::assertSame('refund_gateway_contradiction: refund_amount', $this->paymentRow($paymentId)['review_reason']);
        self::assertCount(0, $this->refundJobs($paymentId), 'Противоречивый документ не ставит письмо');

        $this->deliver($this->refundNotification('rf-unmapped-'.$refundId, $gatewayPaymentId));
        [$unmappedExit, $unmappedOutput] = $this->runApply();

        self::assertSame(0, $unmappedExit, $unmappedOutput);
        self::assertStringContainsString('refund_gateway_id_not_linked', $unmappedOutput);
        self::assertSame('uncertain', $this->refundRow($refundId)['status']);
        self::assertCount(0, $this->refundJobs($paymentId), 'Несопоставленный результат не ставит письмо');
    }

    #[TestDox('Письмо ставится за возврат невосстановленных мест, но не за отменённую долю')]
    public function testOnlyAutomaticUnrestoredSeatRefundsAreNotified(): void
    {
        [, $startedPaymentId, $startedGatewayPaymentId, $startedRefundId] = $this->capturedPaymentWithRefund(RefundReason::CaptureAfterStart);
        [, $cancelledPaymentId, $cancelledGatewayPaymentId, $cancelledRefundId] = $this->capturedPaymentWithRefund(RefundReason::CancelledShare);

        $this->deliver($this->refundNotification($this->link('rf-'.$startedRefundId, $startedRefundId), $startedGatewayPaymentId));
        $this->deliver($this->refundNotification($this->link('rf-'.$cancelledRefundId, $cancelledRefundId), $cancelledGatewayPaymentId));
        [$exitCode, $output] = $this->runApply();

        self::assertSame(0, $exitCode, $output);
        self::assertSame('succeeded', $this->refundRow($startedRefundId)['status']);
        self::assertSame('succeeded', $this->refundRow($cancelledRefundId)['status'], 'Возврат доли остаётся деньгами, а не письмом');
        $started = $this->refundJobs($startedPaymentId);
        self::assertCount(1, $started, 'Полный возврат за списание после начала ставит письмо');
        self::assertSame('99.00', $this->payload($started[0])['amount']);
        self::assertCount(0, $this->refundJobs($cancelledPaymentId), 'Возврат за отменённое место письмо не ставит');
    }

    /** Состояние после того, как исполнитель восстановил внешний ID из сохранённого POST. */
    private function link(string $gatewayRefundId, string $refundId): string
    {
        $refund = $this->em->find(Refund::class, $refundId);
        self::assertInstanceOf(Refund::class, $refund);
        $refund->linkGatewayRefundId($gatewayRefundId, new \DateTimeImmutable());
        $this->em->flush();
        $this->em->clear();

        return $gatewayRefundId;
    }

    #[TestDox('Откат транзакции подтверждения возврата не оставляет ни возврата, ни письма')]
    public function testRollbackRemovesBothTheSettledRefundAndItsLetter(): void
    {
        [, $paymentId, , $refundId] = $this->capturedPaymentWithRefund();

        $this->db->beginTransaction();

        try {
            $this->runRefundWorker();

            self::assertSame('succeeded', $this->refundRow($refundId)['status'], 'Внутри транзакции успех виден');
            self::assertCount(1, $this->refundJobs($paymentId), 'Внутри транзакции задача письма видна');
        } finally {
            $this->db->rollBack();
        }

        self::assertSame('reserved', $this->refundRow($refundId)['status'], 'Откат возвращает возврат в ожидание');
        self::assertCount(0, $this->refundJobs($paymentId), 'Откат не оставляет задания письма');
    }

    /** Чужие задания убираются в откатываемой транзакции, чтобы `DeliverEmail` взял письмо этого возврата. */
    private function assertLetterSaysApologyAndReturnsTheSavedAmount(string $paymentId): void
    {
        $sent = [];
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $sent[] = $email;
            },
        );

        $this->db->beginTransaction();

        try {
            $this->db->executeStatement(
                "DELETE FROM email_delivery WHERE deduplication_key NOT IN (SELECT 'refund:' || id || ':completed' FROM refund WHERE payment_id = ?)",
                [$paymentId],
            );
            // `available_at` хранится с точностью до секунды: делаем свою задачу заведомо доступной.
            $this->db->executeStatement(
                "UPDATE email_delivery SET available_at = CURRENT_TIMESTAMP - interval '1 minute'
                 WHERE deduplication_key IN (SELECT 'refund:' || id || ':completed' FROM refund WHERE payment_id = ?)",
                [$paymentId],
            );
            self::assertTrue((new DeliverEmail($this->db, $mailer, codeAttempts: 2))->deliverNext());
        } finally {
            $this->db->rollBack();
        }

        $letter = $sent[0];
        self::assertSame(self::SUBJECT, $letter->getSubject(), 'Тема письма точная');
        $text = (string) $letter->getTextBody();
        self::assertStringContainsString('К сожалению', $text);
        self::assertStringContainsString('Приносим извинения', $text);
        self::assertStringContainsString('Оплата возвращена: 99.00 RUB', $text);
        self::assertStringContainsString('Митап', $text);
        self::assertStringContainsString('2030-05-04 15:30', $text);
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string, 4: string} группа, платёж, внешний ID платежа, возврат и представитель
     */
    private function capturedPaymentWithRefund(RefundReason $reason = RefundReason::LateCaptureUnrestored): array
    {
        $sourceId = 'refund-email-'.bin2hex(random_bytes(5));
        $this->eventIds[] = $sourceId;
        $this->seedEvent($sourceId, [
            'capacity' => 10,
            'startsAt' => '2030-05-04 12:30:00+00',
            'timezone' => 'Europe/Moscow',
            'priceAmountMinor' => self::SEAT_PRICE,
            'priceCurrency' => 'RUB',
        ]);
        $representative = 'payer-'.$sourceId.'@example.org';
        $authorId = $this->seedUser($representative);
        $this->userIds[] = $authorId;
        $groupId = $this->seedGroup($sourceId, $authorId);

        $seatId = $this->seedSeat($sourceId, $this->seatEmail(0), $authorId, [
            'status' => 'expired',
            'groupId' => $groupId,
            'holdCreatedAt' => (new \DateTimeImmutable('-30 minutes'))->format('Y-m-d H:i:sP'),
            'holdExpiresAt' => (new \DateTimeImmutable('-15 minutes'))->format('Y-m-d H:i:sP'),
        ]);
        $this->db->executeStatement(
            "UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?",
            [self::SEAT_PRICE, $seatId],
        );

        $payment = Payment::offer(
            $this->uuid(),
            $this->em->getReference(RegistrationGroup::class, $groupId),
            1,
            1,
            new \DateTimeImmutable('+15 minutes'),
            'RUB',
            'eh-attempt-'.bin2hex(random_bytes(8)),
            '{"attempt":"'.$sourceId.'"}',
            [[
                'id' => $this->uuid(),
                'registration' => $this->em->getReference(Registration::class, $seatId),
                'amountMinor' => self::SEAT_PRICE,
            ]],
            new \DateTimeImmutable(),
        );
        $this->em->persist($payment);
        $this->em->flush();
        $paymentId = $payment->getId();
        $gatewayPaymentId = 'gw-refund-email-'.bin2hex(random_bytes(4));
        $this->db->executeStatement(
            "UPDATE payment SET status = 'succeeded', gateway_payment_id = ?,
                    captured_at = now() - interval '5 minutes', succeeded_at = now() - interval '4 minutes'
             WHERE id = ?",
            [$gatewayPaymentId, $paymentId],
        );
        $this->em->clear();

        $refundId = self::getContainer()->get(ReserveRefundIntent::class)->reserve(
            new RefundRequest($paymentId, $reason, RefundScope::Payment === $reason->scope() ? null : $seatId, self::SEAT_PRICE),
        )->refund->getId();
        $this->refundIds[] = $refundId;
        // Идемпотентный шлюз вернёт тот же внешний ID на повтор сохранённого POST.
        $this->externalRefundId = 'rf-'.$refundId;

        return [$groupId, $paymentId, $gatewayPaymentId, $refundId, $representative];
    }

    private function installGateway(): void
    {
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ('POST' === $method && str_ends_with($url, '/v1/refunds')) {
                if ('timeout' === $this->postOutcome) {
                    throw new TransportException('timeout_commit');
                }
                $body = json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR);
                self::assertIsArray($body);
                $this->gatewayRefund = [
                    'id' => $this->externalRefundId,
                    'payment_id' => $body['payment_id'],
                    'status' => 'succeeded',
                    'amount' => $body['amount'],
                    'description' => $body['description'] ?? null,
                    'created_at' => '2026-11-30T09:00:00.000Z',
                ];

                return $this->response($this->gatewayRefund);
            }
            if ('GET' === $method && 1 === preg_match('#/v1/refunds/([^/?]+)/?$#', $url, $matches)) {
                if ('unavailable' === $this->getOutcome) {
                    return new MockResponse('{"error":"unavailable"}', ['http_code' => 503]);
                }
                if (($this->gatewayRefund['id'] ?? null) !== $matches[1]) {
                    throw new \LogicException('Неизвестный возврат шлюза');
                }

                return $this->response($this->gatewayRefund);
            }

            throw new \LogicException('Unexpected gateway call '.$method.' '.$url);
        }));
    }

    private function refundNotification(string $externalRefundId, string $gatewayPaymentId, string $amount = '99.00'): string
    {
        return json_encode([
            'id' => 'wh-'.bin2hex(random_bytes(6)),
            'type' => 'notification',
            'event' => 'refund.succeeded',
            'created_at' => '2026-11-30T09:20:00.000Z',
            'object' => [
                'id' => $externalRefundId,
                'payment_id' => $gatewayPaymentId,
                'status' => 'succeeded',
                'amount' => ['value' => $amount, 'currency' => 'RUB'],
                'description' => 'Возврат оплаты',
                'created_at' => '2026-11-30T09:20:00.000Z',
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<string, mixed> */
    private function deliver(string $body): array
    {
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $this->notificationIds[] = (string) $document['id'];
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => (string) $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $this->gatewaySecret()),
        ], $body);
        $response = $this->client->getResponse();
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $receipt = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($receipt);

        return $receipt;
    }

    /** @return array{int, string} */
    private function runApply(): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::APPLY_COMMAND), 'Команда worker зарегистрирована');
        $tester = new CommandTester($application->find(self::APPLY_COMMAND));
        $exitCode = $tester->execute(['--once' => true, '--limit' => 10]);

        return [$exitCode, $tester->getDisplay()];
    }

    private function runRefundWorker(): void
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::REFUND_COMMAND), 'Команда возвратов зарегистрирована');
        $tester = new CommandTester($application->find(self::REFUND_COMMAND));
        $exitCode = $tester->execute(['--once' => true, '--limit' => 10]);
        self::assertSame(0, $exitCode, $tester->getDisplay());
    }

    /** @return list<string> */
    private function refundKeys(): array
    {
        return array_map(static fn (string $refundId): string => 'refund:'.$refundId.':completed', $this->refundIds);
    }

    /** @return list<array{deduplication_key: string, recipient_email: string, template: string, payload: string}> */
    private function refundJobs(string $paymentId): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT deduplication_key, recipient_email, template, payload
             FROM email_delivery
             WHERE deduplication_key IN (SELECT 'refund:' || id || ':completed' FROM refund WHERE payment_id = ?)
             ORDER BY created_at, deduplication_key",
            [$paymentId],
        );
    }

    /** @param array{payload: string} $job */
    private function payload(array $job): array
    {
        $payload = json_decode($job['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /** @return array{id: string, status: string, gateway_refund_id: ?string} */
    private function refundRow(string $refundId): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT id::text AS id, status, gateway_refund_id FROM refund WHERE id = ?',
            [$refundId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string, mixed> */
    private function paymentRow(string $paymentId): array
    {
        $row = $this->db->fetchAssociative('SELECT review_status, review_reason FROM payment WHERE id = ?', [$paymentId]);
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array{id: string, status: string}> */
    private function seatSnapshot(string $groupId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status FROM registration WHERE group_id = ? ORDER BY id',
            [$groupId],
        );
    }

    private function seatEmail(int $index): string
    {
        return 'participant-'.$index.'-'.$this->eventIds[0].'@example.org';
    }

    /** @param array<string, mixed> $document */
    private function response(array $document): MockResponse
    {
        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /** Секрет, которым проверяет приложение, без дублирования значения по умолчанию. */
    private function gatewaySecret(): string
    {
        $secret = $_ENV['PAYMENT_GATEWAY_SECRET'] ?? $_SERVER['PAYMENT_GATEWAY_SECRET'] ?? getenv('PAYMENT_GATEWAY_SECRET');

        return is_string($secret) && '' !== $secret ? $secret : self::DEFAULT_GATEWAY_SECRET;
    }

    private function uuid(): string
    {
        return (string) $this->db->fetchOne('SELECT gen_random_uuid()');
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\Entity\Payment;
use App\Payment\RefundReason;
use App\Payment\RefundRequest;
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

/**
 * Task 2.7: применение подтверждённых результатов возврата из inbox.
 *
 * Сценарии идут через реальные входы: подписанный callback, реальный исполнитель
 * возвратов с подменённым шлюзом и реальный worker уведомлений. Внешний `refund.id` —
 * единственная идентичность операции возврата, поэтому результат сопоставляется
 * только по нему, а не по платежу и сумме. Письмо после возврата — задача 2.4.
 */
#[TestDox('Применение подтверждённых результатов возврата из inbox по внешнему refund.id')]
final class RefundWebhookTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string APPLY_COMMAND = 'app:payment:apply';
    private const string REFUND_COMMAND = 'app:payment:refund';
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';
    private const int SEAT_PRICE = 9900;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];
    /** @var array<string, array<string, mixed>> */
    private array $gatewayRefunds = [];
    /** @var list<string> */
    private array $notificationIds = [];
    private string $postOutcome = 'succeeded';
    private string $getOutcome = 'succeeded';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Один kernel на весь сценарий: принятая строка inbox, исполнитель возвратов,
        // транзакция применения и чтение статуса должны видеть друг друга.
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->eventIds = [];
        $this->userIds = [];
        $this->gatewayRefunds = [];
        $this->notificationIds = [];
        $this->postOutcome = 'succeeded';
        $this->getOutcome = 'succeeded';
        $this->installGateway();
    }

    protected function tearDown(): void
    {
        foreach ($this->eventIds as $eventId) {
            $groups = 'SELECT id FROM registration_group WHERE event_id = ?';
            $this->db->executeStatement(
                "DELETE FROM email_delivery WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                    OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)
                    OR deduplication_key IN (SELECT 'refund:' || f.id || ':completed' FROM refund f WHERE f.payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN (".$groups.')))',
                [$eventId, $eventId, $eventId],
            );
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
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$userId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Ранний webhook возврата ждёт восстановления внешнего refund.id, затем применяется один раз')]
    public function testEarlyRefundResultWaitsForTheRecoveredRefundIdAndIsAppliedOnce(): void
    {
        [$groupId, $paymentId, $gatewayPaymentId, $seatIds, $refundIds] = $this->capturedPaymentWithRefunds(1);
        $refundId = $refundIds[0];
        $externalRefundId = $this->externalRefundId($refundId);
        $storedKey = (string) $this->db->fetchOne('SELECT idempotency_key FROM refund WHERE id = ?', [$refundId]);

        // Результат подписан и сохранён раньше, чем локальная операция узнала
        // внешний ID: ответ на POST потерян уже после фиксации в шлюзе.
        $this->deliver($this->refundNotification($externalRefundId, $gatewayPaymentId));
        [$firstExit, $firstOutput] = $this->runApply();

        self::assertSame(0, $firstExit, $firstOutput);
        self::assertSame('reserved', $this->refundRow($refundId)['status'], 'Несопоставленный результат не меняет операцию');
        self::assertNull($this->refundRow($refundId)['gateway_refund_id']);
        self::assertStringContainsString('refund_gateway_id_not_linked', $firstOutput);

        // Потерянный ответ POST оставляет намерение неопределённым без внешнего ID.
        $this->postOutcome = 'timeout';
        $this->runRefundWorker();
        $waiting = $this->refundRow($refundId);
        self::assertSame('uncertain', $waiting['status']);
        self::assertNull($waiting['gateway_refund_id']);
        self::assertSame('refund_pending', $this->paymentRow($paymentId)['review_status']);
        self::assertSame(0, $this->refundedMinor($paymentId), 'Подтверждённых возвратов нет');
        self::assertSame(self::SEAT_PRICE, $this->pendingRefundMinor($paymentId), 'Назначенная сумма не подтверждена');

        // Тот же сохранённый POST восстанавливает тот же внешний ID, но упавшее чтение
        // оставляет возврат неопределённым — уже связанным с уведомлением.
        $this->postOutcome = 'succeeded';
        $this->getOutcome = 'unavailable';
        $this->runRefundWorker();
        $linked = $this->refundRow($refundId);
        self::assertSame('uncertain', $linked['status']);
        self::assertSame($externalRefundId, $linked['gateway_refund_id']);
        self::assertSame($storedKey, (string) $this->db->fetchOne('SELECT idempotency_key FROM refund WHERE id = ?', [$refundId]), 'Повтор идёт с прежним ключом');

        $jobsBefore = $this->jobCount();
        [$applyExit, $applyOutput] = $this->runApply();

        self::assertSame(0, $applyExit, $applyOutput);
        self::assertSame('succeeded', $this->refundRow($refundId)['status']);
        self::assertSame($externalRefundId, $this->refundRow($refundId)['gateway_refund_id']);
        $payment = $this->paymentRow($paymentId);
        self::assertSame('resolved_refunded', $payment['review_status']);
        self::assertSame('all_assigned_refunds_succeeded', $payment['review_resolution']);
        self::assertSame(self::SEAT_PRICE, $this->refundedMinor($paymentId));
        self::assertSame(0, $this->pendingRefundMinor($paymentId));
        self::assertSame($jobsBefore + 1, $this->jobCount(), 'Применение подтверждённого возврата ставит одно письмо');
        self::assertCount(1, $seatIds);
        self::assertSame(['expired'], array_column($this->seatSnapshot($groupId), 'status'), 'Возврат не трогает места');

        $notificationId = $this->notificationIds[0];
        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('processed', $accepted['processing_status']);
        self::assertSame('refund_succeeded_applied', $accepted['result']);

        $resolvedAt = $payment['review_resolved_at'];
        $jobsAfterApply = $this->jobCount();
        $this->deliver($this->refundNotification($externalRefundId, $gatewayPaymentId));
        [$duplicateExit, $duplicateOutput] = $this->runApply();

        self::assertSame(0, $duplicateExit, $duplicateOutput);
        self::assertStringContainsString('refund_already_succeeded', $duplicateOutput);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ? AND status = ?', [$paymentId, 'succeeded']), 'Второго возврата нет');
        self::assertSame(self::SEAT_PRICE, $this->refundedMinor($paymentId), 'Денежный итог не изменился');
        self::assertSame($resolvedAt, $this->paymentRow($paymentId)['review_resolved_at'], 'Итог не переписан');
        self::assertSame($jobsAfterApply, $this->jobCount(), 'Второе задание письма не поставлено');
    }

    #[TestDox('История учитывает поздний валидный webhook уже завершённого исполнителем возврата без второго перехода')]
    public function testHistoryReceivesLateWebhookAfterRefundWorkerSettlesOnce(): void
    {
        [, $paymentId, $gatewayPaymentId, $seatIds, $refundIds] = $this->capturedPaymentWithRefunds(2);
        $this->runRefundWorker();
        self::assertSame('succeeded', $this->refundRow($refundIds[0])['status']);
        $transitions = $this->db->fetchAllAssociative(
            'SELECT * FROM financial_status_history WHERE refund_id IN (SELECT id FROM refund WHERE payment_id = ?) ORDER BY id',
            [$paymentId],
        );
        $jobs = $this->jobCount();

        $adminId = $this->seedUser('refund-history-'.bin2hex(random_bytes(5)).'@example.org');
        $this->userIds[] = $adminId;
        $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $adminId]);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$adminId, hash('sha256', $token)],
        );
        $before = $this->readSucceededRefundHistory($seatIds[0], $token);
        self::assertNull($before['receivedAt']);

        $externalRefundId = $this->externalRefundId($refundIds[0]);
        $this->deliver($this->refundNotification($externalRefundId, $gatewayPaymentId, '50.00'));
        $this->deliver($this->refundNotification($this->externalRefundId($refundIds[1]), $gatewayPaymentId));
        [$exitCode, $output] = $this->runApply();
        self::assertSame(0, $exitCode, $output);
        self::assertSame('refund_document_conflict_refund_amount', $this->acceptedRow($this->notificationIds[0])['result']);
        self::assertSame('refund_already_succeeded', $this->acceptedRow($this->notificationIds[1])['result']);
        self::assertSame($before, $this->readSucceededRefundHistory($seatIds[0], $token), 'Чужой возврат и конфликтный документ не дают receivedAt');

        $this->deliver($this->refundNotification($externalRefundId, $gatewayPaymentId));
        [$exitCode, $output] = $this->runApply();
        self::assertSame(0, $exitCode, $output);
        self::assertSame('refund_already_succeeded', $this->acceptedRow($this->notificationIds[2])['result']);
        $receivedAt = $this->db->fetchOne('SELECT received_at FROM payment_webhook WHERE gateway_event_id = ?', [$this->notificationIds[2]]);
        $history = $this->readSucceededRefundHistory($seatIds[0], $token);
        self::assertNotNull($history['receivedAt']);
        self::assertEquals(new \DateTimeImmutable($receivedAt), new \DateTimeImmutable($history['receivedAt']));
        self::assertSame(array_replace($before, ['receivedAt' => $history['receivedAt']]), $history);

        $this->deliver($this->refundNotification($externalRefundId, $gatewayPaymentId));
        [$exitCode, $output] = $this->runApply();
        self::assertSame(0, $exitCode, $output);
        self::assertSame($history, $this->readSucceededRefundHistory($seatIds[0], $token));
        self::assertSame($transitions, $this->db->fetchAllAssociative(
            'SELECT * FROM financial_status_history WHERE refund_id IN (SELECT id FROM refund WHERE payment_id = ?) ORDER BY id',
            [$paymentId],
        ), 'Поздние уведомления не создают повторных финансовых переходов');
        self::assertSame($jobs, $this->jobCount(), 'Поздние уведомления не ставят повторные письма');
    }

    #[TestDox('Два возврата равной суммы одного платежа остаются разными операциями и считаются раздельно')]
    public function testTwoEqualRefundsOfOnePaymentStayDistinct(): void
    {
        [$groupId, $paymentId, $gatewayPaymentId, $seatIds, $refundIds] = $this->capturedPaymentWithRefunds(2);
        $firstRefundId = $refundIds[0];
        $secondRefundId = $refundIds[1];
        $firstExternalId = $this->externalRefundId($firstRefundId);
        $secondExternalId = $this->externalRefundId($secondRefundId);
        self::assertNotSame($firstExternalId, $secondExternalId);
        self::assertCount(2, $seatIds);

        $this->getOutcome = 'unavailable';
        $this->runRefundWorker();
        self::assertSame($firstExternalId, $this->refundRow($firstRefundId)['gateway_refund_id']);
        self::assertSame($secondExternalId, $this->refundRow($secondRefundId)['gateway_refund_id']);
        $this->getOutcome = 'succeeded';

        $status = $this->readStatus($groupId);
        self::assertSame(0, $status['payment']['refundedAmountMinor']);
        self::assertSame(self::SEAT_PRICE * 2, $status['payment']['pendingRefundAmountMinor']);

        $this->deliver($this->refundNotification($firstExternalId, $gatewayPaymentId));
        [$firstExit, $firstOutput] = $this->runApply();

        self::assertSame(0, $firstExit, $firstOutput);
        self::assertSame('succeeded', $this->refundRow($firstRefundId)['status']);
        self::assertSame('uncertain', $this->refundRow($secondRefundId)['status'], 'Равная сумма не подтверждает чужой возврат');
        self::assertSame($secondExternalId, $this->refundRow($secondRefundId)['gateway_refund_id'], 'Внешний ID второго возврата не подменён');
        $waiting = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $waiting['review_status'], 'Второй возврат ещё не подтверждён');
        self::assertSame('refund_result_pending: another refund awaits its result', $waiting['review_reason']);

        $status = $this->readStatus($groupId);
        self::assertSame(self::SEAT_PRICE, $status['payment']['refundedAmountMinor']);
        self::assertSame(self::SEAT_PRICE, $status['payment']['pendingRefundAmountMinor']);

        $this->deliver($this->refundNotification($secondExternalId, $gatewayPaymentId));
        [$secondExit, $secondOutput] = $this->runApply();

        self::assertSame(0, $secondExit, $secondOutput);
        self::assertSame('succeeded', $this->refundRow($secondRefundId)['status']);
        $resolved = $this->paymentRow($paymentId);
        self::assertSame('resolved_refunded', $resolved['review_status']);
        self::assertSame('all_assigned_refunds_succeeded', $resolved['review_resolution']);
        self::assertSame(self::SEAT_PRICE * 2, $this->refundedMinor($paymentId));
        self::assertSame(0, $this->pendingRefundMinor($paymentId));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Возвраты не складываются в один');

        $status = $this->readStatus($groupId);
        self::assertSame(self::SEAT_PRICE * 2, $status['payment']['refundedAmountMinor']);
        self::assertSame(0, $status['payment']['pendingRefundAmountMinor']);
        self::assertSame(['expired', 'expired'], array_column($this->seatSnapshot($groupId), 'status'));
    }

    #[TestDox('Документ возврата с чужой суммой не подтверждает операцию и остаётся диагностируемым')]
    public function testContradictingRefundDocumentIsNotApplied(): void
    {
        [, $paymentId, $gatewayPaymentId, , $refundIds] = $this->capturedPaymentWithRefunds(1);
        $refundId = $refundIds[0];
        $externalRefundId = $this->externalRefundId($refundId);

        $this->getOutcome = 'unavailable';
        $this->runRefundWorker();
        $this->getOutcome = 'succeeded';
        self::assertSame($externalRefundId, $this->refundRow($refundId)['gateway_refund_id']);

        $this->deliver($this->refundNotification($externalRefundId, $gatewayPaymentId, '50.00'));
        [$exitCode, $output] = $this->runApply();

        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('refund_document_conflict_refund_amount', $output);
        self::assertSame('uncertain', $this->refundRow($refundId)['status'], 'Успех не записан');
        self::assertSame(0, $this->refundedMinor($paymentId));
        self::assertSame(self::SEAT_PRICE, $this->pendingRefundMinor($paymentId), 'Назначенная сумма не стала выполненной');
        $payment = $this->paymentRow($paymentId);
        self::assertSame('refund_pending', $payment['review_status']);
        self::assertSame('refund_gateway_contradiction: refund_amount', $payment['review_reason']);
        self::assertSame('processed', $this->acceptedRow($this->notificationIds[0])['processing_status']);
    }

    /**
     * Ставит подменённый шлюз возвратов в текущий контейнер.
     *
     * Внешний `refund.id` выводится из сохранённого `Idempotency-Key`, как это
     * делает идемпотентный шлюз: повтор POST возвращает ту же операцию, а две
     * равные суммы различаются ключами долей.
     */
    private function installGateway(): void
    {
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
            if ('POST' === $method && str_ends_with($url, '/v1/refunds')) {
                $refundId = (string) $this->db->fetchOne(
                    'SELECT id::text FROM refund WHERE idempotency_key = ?',
                    [$this->idempotencyKey($options)],
                );
                self::assertNotSame('', $refundId, 'Шлюз получает сохранённый ключ возврата');
                $document = $this->gatewayRefundDocument($refundId, $this->requestBody($options));
                $this->gatewayRefunds[$document['id']] = $document;
                if ('timeout' === $this->postOutcome) {
                    throw new TransportException('timeout_commit');
                }

                return $this->response($document);
            }
            if ('GET' === $method && 1 === preg_match('#/v1/refunds/([^/?]+)/?$#', $url, $matches)) {
                if ('unavailable' === $this->getOutcome) {
                    return new MockResponse('{"error":"unavailable"}', ['http_code' => 503]);
                }
                $document = $this->gatewayRefunds[$matches[1]] ?? throw new \LogicException('Неизвестный возврат шлюза');

                return $this->response($document);
            }

            throw new \LogicException('Unexpected gateway call '.$method.' '.$url);
        }));
    }

    /**
     * Списанный платёж группы с равными долями и сохранёнными намерениями возврата.
     *
     * @return array{0: string, 1: string, 2: string, 3: list<string>, 4: list<string>}
     *                                                                               группа, платёж, внешний ID платежа, места и возвраты
     */
    private function capturedPaymentWithRefunds(int $seats): array
    {
        $sourceId = 'refund-webhook-'.bin2hex(random_bytes(5));
        $this->eventIds[] = $sourceId;
        $this->seedEvent($sourceId, ['capacity' => 10, 'priceAmountMinor' => self::SEAT_PRICE, 'priceCurrency' => 'RUB']);
        $authorId = $this->seedUser($sourceId.'-author@example.org');
        $this->userIds[] = $authorId;
        $groupId = $this->seedGroup($sourceId, $authorId);

        $seatIds = [];
        $lines = [];
        for ($index = 0; $index < $seats; ++$index) {
            $seatId = $this->seedSeat($sourceId, $sourceId.'-seat-'.$index.'@example.org', $authorId, [
                'status' => 'expired',
                'groupId' => $groupId,
                'holdCreatedAt' => (new \DateTimeImmutable('-30 minutes'))->format('Y-m-d H:i:sP'),
                'holdExpiresAt' => (new \DateTimeImmutable('-15 minutes'))->format('Y-m-d H:i:sP'),
            ]);
            $this->db->executeStatement(
                "UPDATE registration SET price_amount_minor = ?, price_currency = 'RUB' WHERE id = ?",
                [self::SEAT_PRICE, $seatId],
            );
            $seatIds[] = $seatId;
            $lines[] = [
                'id' => $this->uuid(),
                'registration' => $this->em->getReference(Registration::class, $seatId),
                'amountMinor' => self::SEAT_PRICE,
            ];
        }

        $payment = Payment::offer(
            $this->uuid(),
            $this->em->getReference(RegistrationGroup::class, $groupId),
            1,
            1,
            new \DateTimeImmutable('+15 minutes'),
            'RUB',
            'eh-attempt-'.bin2hex(random_bytes(8)),
            '{"attempt":"'.$sourceId.'"}',
            $lines,
            new \DateTimeImmutable(),
        );
        $this->em->persist($payment);
        $this->em->flush();
        $paymentId = $payment->getId();
        $gatewayPaymentId = 'gw-refund-'.bin2hex(random_bytes(4));
        $this->db->executeStatement(
            "UPDATE payment SET status = 'succeeded', gateway_payment_id = ?,
                    captured_at = now() - interval '5 minutes', succeeded_at = now() - interval '4 minutes'
             WHERE id = ?",
            [$gatewayPaymentId, $paymentId],
        );
        $this->em->clear();

        $refundIds = [];
        foreach ($seatIds as $seatId) {
            $refundIds[] = self::getContainer()->get(ReserveRefundIntent::class)->reserve(
                new RefundRequest($paymentId, RefundReason::LateCaptureUnrestored, $seatId, self::SEAT_PRICE),
            )->refund->getId();
        }

        return [$groupId, $paymentId, $gatewayPaymentId, $seatIds, $refundIds];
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

    private function deliver(string $body): void
    {
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $this->notificationIds[] = (string) $document['id'];
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => (string) $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $this->gatewaySecret()),
        ], $body);
        self::assertSame(202, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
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

    /** @return array<string, mixed> */
    private function readStatus(string $groupId): array
    {
        $userId = (string) $this->db->fetchOne('SELECT created_by::text FROM registration_group WHERE id = ?', [$groupId]);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$userId, hash('sha256', $token)],
        );
        $this->client->request('GET', '/api/v1/registration-groups/'.rawurlencode($groupId).'/payment-status', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    /** @return array<string, mixed> */
    private function readSucceededRefundHistory(string $seatId, string $token): array
    {
        $this->client->request('GET', '/api/v1/admin/registrations/'.$seatId.'/history', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ]);
        $response = $this->client->getResponse();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $facts = array_values(array_filter($body['timeline'], static fn (array $fact): bool => 'refund' === $fact['kind'] && 'succeeded' === $fact['toStatus']));
        self::assertCount(1, $facts);

        return $facts[0];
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
        $row = $this->db->fetchAssociative(
            "SELECT review_status, review_reason, review_resolution,
                    to_char(review_resolved_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS') AS review_resolved_at
             FROM payment WHERE id = ?",
            [$paymentId],
        );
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

    /** @return array<string, mixed> */
    private function acceptedRow(string $notificationId): array
    {
        $row = $this->db->fetchAssociative(
            'SELECT processing_status, result, payment_id::text AS payment_id, processed_at
             FROM payment_webhook WHERE gateway_event_id = ?',
            [$notificationId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function refundedMinor(string $paymentId): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(amount_minor), 0)::text FROM refund WHERE payment_id = ? AND status = 'succeeded'",
            [$paymentId],
        );
    }

    private function pendingRefundMinor(string $paymentId): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(amount_minor), 0)::text FROM refund WHERE payment_id = ? AND status IN ('reserved', 'uncertain')",
            [$paymentId],
        );
    }

    private function jobCount(): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery');
    }

    private function externalRefundId(string $refundId): string
    {
        return 'rf-'.$refundId;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function gatewayRefundDocument(string $refundId, array $body): array
    {
        return [
            'id' => $this->externalRefundId($refundId),
            'payment_id' => $body['payment_id'],
            'status' => 'succeeded',
            'amount' => $body['amount'],
            'description' => $body['description'] ?? null,
            'created_at' => '2026-11-30T09:00:00.000Z',
        ];
    }

    /** @param array<string, mixed> $document */
    private function response(array $document): MockResponse
    {
        return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), [
            'http_code' => 200,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /** @param array<string, mixed> $options */
    private function requestBody(array $options): array
    {
        return json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $options */
    private function idempotencyKey(array $options): ?string
    {
        foreach ($options['headers'] as $header) {
            if (0 === strncasecmp($header, 'Idempotency-Key:', 16)) {
                return trim(substr($header, 16));
            }
        }

        return null;
    }

    /** Секрет, которым проверяет приложение, без дублирования его значения по умолчанию. */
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

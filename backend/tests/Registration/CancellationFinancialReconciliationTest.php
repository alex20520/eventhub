<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\Participant;
use App\Notification\DeliverEmail;
use App\Notification\EmailQueue;
use App\Payment\Entity\Payment;
use App\Payment\PaymentRecoveryOutcome;
use App\Payment\ReconcilePaymentAttempts;
use App\Payment\RecoverRefunds;
use App\Payment\RefundRecoveryOutcome;
use App\Payment\Repository\PaymentRecoveryRepository;
use App\Registration\CancelRegistration;
use App\Registration\CreateRegistration;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;

#[TestDox('Долговечная финансовая обработка реальной отмены')]
final class CancellationFinancialReconciliationTest extends KernelTestCase
{
    use RegistrationFixtures;

    private EntityManagerInterface $manager;
    private string $eventId;
    private string $authorId;
    private string $groupId;
    private string $paymentId;
    private string $seatId;
    private string $siblingId;
    private string $gatewayId;
    private \Closure $respond;
    /** @var list<array{method: string, body: string, headers: array}> */
    private array $requests = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->eventId = 'cancellation-finance-'.bin2hex(random_bytes(5));
        $email = $this->eventId.'@example.org';
        $this->authorId = $this->seedUser($email);
        $this->seedEvent($this->eventId, ['priceAmountMinor' => 100, 'priceCurrency' => 'RUB']);
        $group = self::getContainer()->get(CreateRegistration::class)->create(
            $this->authorId, $email, $this->eventId,
            [new SeatParticipant('Первый', 'first-'.$email), new SeatParticipant('Второй', 'second-'.$email)], null,
        );
        $this->groupId = $group->groupId;
        [$this->seatId, $this->siblingId] = array_column($group->seats, 'registrationId');
        $this->paymentId = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
        $this->gatewayId = 'gw-'.$this->paymentId;
        $body = json_encode([
            'amount' => ['value' => '2.00', 'currency' => 'RUB'],
            'metadata' => $this->metadata(),
        ], JSON_THROW_ON_ERROR);
        $payment = Payment::offer(
            $this->paymentId, $this->manager->find(RegistrationGroup::class, $this->groupId),
            1, 1, $group->holdExpiresAt, 'RUB', 'test-'.$this->paymentId, $body,
            array_map(fn (string $id): array => [
                'id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
                'registration' => $this->manager->find(Registration::class, $id), 'amountMinor' => 100,
            ], [$this->seatId, $this->siblingId]),
            new \DateTimeImmutable(),
        );
        $payment->recordGatewayPending($this->gatewayId, 'https://gateway.test/old', new \DateTimeImmutable());
        $this->manager->persist($payment);
        $this->manager->flush();
        $this->installGateway(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');
        self::getContainer()->set('mailer', $mailer);
    }

    protected function tearDown(): void
    {
        $this->db->executeStatement('DELETE FROM email_delivery WHERE deduplication_key = ?', ['finance-test:'.$this->eventId]);
        $this->db->executeStatement('DELETE FROM refund WHERE payment_id = ?', [$this->paymentId]);
        $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id = ?', [$this->paymentId]);
        $this->db->executeStatement('DELETE FROM payment WHERE id = ?', [$this->paymentId]);
        $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id = ?', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE group_id = ?)', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM registration_cancellation WHERE registration_id IN (SELECT id FROM registration WHERE group_id = ?)', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM registration WHERE group_id = ?', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM registration_group WHERE id = ?', [$this->groupId]);
        $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
        $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$this->authorId]);
        parent::tearDown();
    }

    #[TestDox('Без webhook снятая попытка остаётся заданием сверки после сбоя и перезапуска')]
    public function testUnfinishedAttemptIsNotTreatedAsUnpaidWithoutWebhook(): void
    {
        $this->cancel();
        self::assertSame([], $this->requests, 'Отмена не вызывает шлюз или SMTP');
        $snapshot = $this->snapshot();
        self::assertContains($this->paymentId, self::getContainer()->get(PaymentRecoveryRepository::class)->unfinishedAttemptIds(25));
        self::assertFalse($this->db->fetchOne('SELECT offered FROM payment WHERE id = ?', [$this->paymentId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment_webhook WHERE payment_id = ?', [$this->paymentId]));

        $this->restart();
        $waiting = self::getContainer()->get(ReconcilePaymentAttempts::class)->reconcile(25);
        self::assertCount(1, $waiting);
        self::assertSame(PaymentRecoveryOutcome::Waiting, $waiting[0]->outcome);
        self::assertSame('gateway_outcome_unknown', $waiting[0]->reason);
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame('pending', $this->db->fetchOne('SELECT status FROM payment WHERE id = ?', [$this->paymentId]));

        $this->restart();
        $capturedAt = (new \DateTimeImmutable($snapshot['cancelled_at']))->modify('-1 minute')->format('Y-m-d\TH:i:s.vP');
        $this->respond = fn (): MockResponse => new MockResponse(json_encode([
            'id' => $this->gatewayId, 'status' => 'succeeded',
            'amount' => ['value' => '2.00', 'currency' => 'RUB'],
            'captured_at' => $capturedAt, 'metadata' => $this->metadata(),
        ], JSON_THROW_ON_ERROR));
        $recovered = self::getContainer()->get(ReconcilePaymentAttempts::class)->reconcile(25);
        self::assertCount(1, $recovered);
        self::assertSame(PaymentRecoveryOutcome::Recovered, $recovered[0]->outcome);
        self::assertSame('succeeded', $this->db->fetchOne('SELECT status FROM payment WHERE id = ?', [$this->paymentId]));
        self::assertNull($this->db->fetchOne('SELECT accounted_at FROM payment WHERE id = ?', [$this->paymentId]), 'Сверка не подменяет применение подписанного уведомления');
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$this->paymentId]));
        $this->assertOneCancellation();
    }

    #[TestDox('Отмена атомарно назначает возврат, сбой шлюза и рестарт продолжают ту же операцию')]
    public function testRefundIsCommittedWithCancellationAndResumedWithoutAnotherCancellation(): void
    {
        $this->accountPayment();
        self::getContainer()->get(EmailQueue::class)->enqueue(
            'finance-test:'.$this->eventId, $this->eventId.'@example.org', 'registration_confirmed', [
                'group_id' => $this->groupId, 'registration_id' => $this->seatId,
                'event_id' => $this->eventId, 'event_title' => 'Митап',
                'starts_at' => (new \DateTimeImmutable('+30 days'))->format(\DateTimeInterface::ATOM),
                'timezone' => 'Europe/Moscow', 'participant_name' => 'Первый',
            ],
        );
        // TIMESTAMP(0) может округлить время доступности нового письма в будущее.
        $this->db->executeStatement(
            "UPDATE email_delivery SET available_at = CURRENT_TIMESTAMP - interval '1 minute' WHERE deduplication_key = ?",
            ['finance-test:'.$this->eventId],
        );
        $observer = DriverManager::getConnection($this->db->getParams());
        $listener = new class($this->db, $observer, $this->seatId) {
            public bool $sawIntent = false;
            public function __construct(private Connection $db, private Connection $observer, private string $seatId) {}
            public function postFlush(): void
            {
                $this->sawIntent = 1 === (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE registration_id = ?', [$this->seatId]);
                \PHPUnit\Framework\Assert::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM refund WHERE registration_id = ?', [$this->seatId]));
                \PHPUnit\Framework\Assert::assertSame(0, (int) $this->observer->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]));
            }
        };
        $this->manager->getEventManager()->addEventListener([Events::postFlush], $listener);
        try {
            $this->cancel();
        } finally {
            $this->manager->getEventManager()->removeEventListener([Events::postFlush], $listener);
        }
        self::assertTrue($listener->sawIntent);
        self::assertSame(1, (int) $observer->fetchOne('SELECT count(*) FROM refund WHERE registration_id = ?', [$this->seatId]));
        $observer->close();
        self::assertSame([], $this->requests);
        $snapshot = $this->snapshot();
        $intent = $this->refund();
        self::assertSame('100', $intent['amount_minor'], 'Берётся доля платежа, а не изменённая цена события');
        self::assertSame('reserved', $intent['status']);

        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willThrowException(new TransportException('smtp_unavailable'));
        self::assertTrue((new DeliverEmail($this->db, $mailer, 5))->deliverNext());
        self::assertSame(TransportException::class, $this->db->fetchOne('SELECT last_error FROM email_delivery WHERE deduplication_key = ?', ['finance-test:'.$this->eventId]));
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame($intent, $this->refund());

        $failed = self::getContainer()->get(RecoverRefunds::class)->recover(25);
        self::assertCount(1, $failed);
        self::assertSame(RefundRecoveryOutcome::Waiting, $failed[0]->outcome);
        self::assertSame('uncertain', $this->refund()['status']);
        self::assertSame($snapshot, $this->snapshot());

        $this->restart();
        $this->respond = fn (): MockResponse => new MockResponse(json_encode([
            'id' => 'refund-'.$this->paymentId, 'payment_id' => $this->gatewayId,
            'status' => 'succeeded', 'amount' => ['value' => '1.00', 'currency' => 'RUB'],
        ], JSON_THROW_ON_ERROR));
        $recovered = self::getContainer()->get(RecoverRefunds::class)->recover(25);
        self::assertCount(1, $recovered);
        self::assertSame(RefundRecoveryOutcome::Recovered, $recovered[0]->outcome);
        self::assertSame('succeeded', $this->refund()['status']);
        self::assertSame($intent['id'], $this->refund()['id']);
        self::assertSame($intent['idempotency_key'], $this->refund()['idempotency_key']);
        self::assertSame($intent['request_body'], $this->refund()['request_body']);
        self::assertSame($this->requests[0]['body'], $this->requests[1]['body']);
        self::assertSame($this->requests[0]['headers'], $this->requests[1]['headers']);
        self::assertSame($snapshot, $this->snapshot());
        $this->assertOneCancellation();
    }

    #[TestDox('Известное списание внутри 24 часов не назначает лишний возврат')]
    public function testKnownCaptureInside24HoursDoesNotScheduleARefund(): void
    {
        $this->accountPayment();
        $this->db->executeStatement("UPDATE event_content SET starts_at = now() + interval '12 hours' WHERE source_id = ?", [$this->eventId]);
        $this->cancel();
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$this->paymentId]));
        self::assertSame([], $this->requests);
        $this->assertOneCancellation();
    }

    #[TestDox('Ошибка до commit откатывает реальное намерение возврата вместе с отменой')]
    public function testRollbackRemovesTheRefundIntentAsWellAsCancellation(): void
    {
        $this->accountPayment();
        $listener = new class($this->db, $this->seatId) {
            public function __construct(private Connection $db, private string $seatId) {}
            public function postFlush(): void
            {
                \PHPUnit\Framework\Assert::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE registration_id = ?', [$this->seatId]));
                throw new \RuntimeException('failure_before_commit');
            }
        };
        $this->manager->getEventManager()->addEventListener([Events::postFlush], $listener);
        try {
            $this->cancel();
            self::fail('Ожидался сбой после сохранения намерения, до commit.');
        } catch (\RuntimeException $error) {
            self::assertSame('failure_before_commit', $error->getMessage());
        } finally {
            $this->manager->getEventManager()->removeEventListener([Events::postFlush], $listener);
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$this->paymentId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]));
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$this->seatId]));
        self::assertSame('confirmed', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$this->seatId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]));
        self::assertSame([], $this->requests);
    }

    private function accountPayment(): void
    {
        $payment = $this->manager->find(Payment::class, $this->paymentId);
        $payment->applySignedSuccess($this->gatewayId, new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable(), new \DateTimeImmutable());
        $payment->markAccounted(new \DateTimeImmutable());
        foreach ([$this->seatId, $this->siblingId] as $id) {
            $this->manager->find(Registration::class, $id)->confirm(new \DateTimeImmutable());
        }
        $this->manager->flush();
        $this->db->executeStatement('UPDATE event_content SET price_amount_minor = 999 WHERE source_id = ?', [$this->eventId]);
    }

    private function cancel(): void
    {
        self::getContainer()->get(CancelRegistration::class)->cancel(new Participant(
            $this->authorId, $this->eventId.'@example.org', [], '', '',
        ), $this->seatId);
    }

    private function snapshot(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]);
    }

    private function refund(): array
    {
        return $this->db->fetchAssociative("SELECT id, amount_minor::text, status, idempotency_key, encode(request_body, 'hex') AS request_body FROM refund WHERE payment_id = ?", [$this->paymentId]);
    }

    private function assertOneCancellation(): void
    {
        self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$this->seatId]));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$this->seatId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]));
    }

    private function metadata(): array
    {
        return ['order_id' => $this->groupId, 'payment_attempt_id' => $this->paymentId, 'payment_version' => '1'];
    }

    private function restart(): void
    {
        $previous = $this->db;
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertNotSame($previous, $this->db);
        $this->installGateway(static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));
    }

    private function installGateway(\Closure $respond): void
    {
        $this->respond = $respond;
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Внешняя обработка выполняется только после commit');
            self::assertSame('cancelled', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$this->seatId]));
            $this->requests[] = ['method' => $method, 'body' => (string) ($options['body'] ?? ''), 'headers' => $options['headers']];

            return ($this->respond)();
        }));
    }
}

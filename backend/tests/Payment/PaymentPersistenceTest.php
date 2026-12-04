<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Entity\PaymentWebhook;
use App\Payment\PaymentReviewStatus;
use App\Payment\PaymentStatus;
use App\Payment\PaymentWebhookEventType;
use App\Payment\PaymentWebhookStatus;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261129200715;
use DoctrineMigrations\Version20261129212741;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Covers task 1.1 only: stored attempts with an immutable seat breakdown, the
 * durable notification inbox and the additive migration. Creating a payment,
 * applying notifications and refunds belong to later tasks.
 */
#[TestDox('Хранение попыток оплаты и уведомлений шлюза')]
final class PaymentPersistenceTest extends KernelTestCase
{
    use RegistrationFixtures;

    private EntityManagerInterface $em;
    private string $sourceId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->sourceId = 'payment-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Попытка сохраняет версию, ключ, точное тело, крупную сумму, разбивку и время списания с микросекундами')]
    public function testAttemptRoundTripKeepsExactSnapshot(): void
    {
        [$groupId, $firstSeatId, $secondSeatId] = $this->seedPaidGroup(2);
        $body = '{"amount":{"value":"90071992547409.93","currency":"RUB"},"description":"Оплата заявки — Митап","metadata":{"group_id":"'.$groupId.'"}}';
        $payment = $this->offerAttempt(
            $groupId,
            [['id' => $firstSeatId, 'price' => 9007199254740000], ['id' => $secondSeatId, 'price' => 993]],
            attemptNumber: 2,
            version: 4,
            idempotencyKey: 'attempt-2-'.$this->sourceId,
            body: $body,
        );
        $paymentId = $payment->getId();

        self::assertSame(9007199254740993, $payment->getAmountMinor());
        self::assertSame('9007199254740993', $this->db->fetchOne('SELECT amount_minor::text FROM payment WHERE id = ?', [$paymentId]));
        // PDO returns bytea as a stream, so the SQL check decodes the stored bytes.
        self::assertSame($body, $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM payment WHERE id = ?", [$paymentId]));
        self::assertSame('attempt-2-'.$this->sourceId, $this->db->fetchOne('SELECT idempotency_key FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame(4, (int) $this->db->fetchOne('SELECT payment_version FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT attempt_number FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame('2026-11-30 09:15:00', $this->db->fetchOne(
            "SELECT to_char(hold_expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM payment WHERE id = ?",
            [$paymentId],
        ));
        self::assertSame(
            ['9007199254740000', '993'],
            $this->db->fetchFirstColumn(
                'SELECT price_amount_minor::text FROM payment_breakdown WHERE payment_id = ? ORDER BY payment_breakdown.price_amount_minor DESC',
                [$paymentId],
            ),
        );
        self::assertSame('bytea', $this->columnType('payment', 'request_body'));
        self::assertSame('bigint', $this->columnType('payment', 'amount_minor'));
        self::assertSame(6, (int) $this->db->fetchOne(
            "SELECT datetime_precision FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'payment' AND column_name = 'captured_at'",
        ));

        $this->em->clear();
        $loaded = $this->em->find(Payment::class, $paymentId);
        self::assertInstanceOf(Payment::class, $loaded);
        self::assertSame(PaymentStatus::Created, $loaded->getStatus());
        self::assertTrue($loaded->isOffered());
        self::assertSame(PaymentReviewStatus::NotRequired, $loaded->getReviewStatus());
        self::assertSame(9007199254740993, $loaded->getAmountMinor());
        self::assertSame('RUB', $loaded->getCurrency());
        self::assertSame($body, $loaded->getRequestBody());
        self::assertSame('attempt-2-'.$this->sourceId, $loaded->getIdempotencyKey());
        self::assertSame(4, $loaded->getPaymentVersion());
        self::assertSame(2, $loaded->getAttemptNumber());
        self::assertSame('2026-11-30 09:15:00', $loaded->getHoldExpiresAt()->format('Y-m-d H:i:s'));
        self::assertSame([
            $firstSeatId => 9007199254740000,
            $secondSeatId => 993,
        ], $this->breakdown($loaded));

        // The gateway sends an ISO instant with milliseconds. A write through
        // the regular ORM flush must keep the exact microsecond value and
        // normalise the zone. The success transition itself belongs to a later
        // task, so only the stored fact is set here, as CancellationMigrationTest
        // does for `cancelledAt`.
        $capturedAt = new \ReflectionProperty(Payment::class, 'capturedAt');
        $capturedAt->setValue($loaded, new \DateTimeImmutable('2026-11-30 21:59:00.123456+03:00'));
        $this->em->flush();
        $this->em->clear();

        $captured = $this->em->find(Payment::class, $paymentId);
        self::assertInstanceOf(Payment::class, $captured);
        self::assertSame('2026-11-30 18:59:00.123456', $captured->getCapturedAt()?->format('Y-m-d H:i:s.u'));
        self::assertSame(
            '2026-11-30 18:59:00.123456',
            $this->db->fetchOne(
                "SELECT to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM payment WHERE id = ?",
                [$paymentId],
            ),
            'Запись через ORM сохраняет микросекунды',
        );

        $capturedAt->setValue($captured, new \DateTimeImmutable('2026-11-30 21:59:00.123000+03:00'));
        $this->em->flush();
        $this->em->clear();
        $millisecond = $this->em->find(Payment::class, $paymentId);
        self::assertInstanceOf(Payment::class, $millisecond);
        self::assertSame('2026-11-30 18:59:00.123000', $millisecond->getCapturedAt()?->format('Y-m-d H:i:s.u'));
        self::assertSame(
            '2026-11-30 18:59:00.123000',
            $this->db->fetchOne(
                "SELECT to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM payment WHERE id = ?",
                [$paymentId],
            ),
            'Запись через ORM сохраняет миллисекунды',
        );
    }

    #[TestDox('База допускает только одну предлагаемую попытку для версии состава группы')]
    public function testOnlyOneOfferedAttemptPerCompositionVersionIsStored(): void
    {
        [$groupId, $seatId] = $this->seedPaidGroup();
        $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]]);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]], attemptNumber: 2);
    }

    #[TestDox('Окончательный отказ снимает предложение, не меняет снимок и позволяет новую попытку на той же версии')]
    public function testReleasedAttemptKeepsItsSnapshotAndAllowsANewOfferedAttempt(): void
    {
        [$groupId, $seatId] = $this->seedPaidGroup();
        $first = $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]]);
        $firstId = $first->getId();
        $firstBody = $first->getRequestBody();
        $firstKey = $first->getIdempotencyKey();

        $first->releaseOffer(new \DateTimeImmutable('2026-11-30 09:05:00+00'));
        $this->em->flush();
        $second = $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]], attemptNumber: 2);

        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ? AND offered', [$groupId]));

        $this->em->clear();
        $storedFirst = $this->em->find(Payment::class, $firstId);
        self::assertInstanceOf(Payment::class, $storedFirst);
        self::assertFalse($storedFirst->isOffered());
        self::assertSame(PaymentStatus::Created, $storedFirst->getStatus());
        self::assertSame($firstBody, $storedFirst->getRequestBody());
        self::assertSame($firstKey, $storedFirst->getIdempotencyKey());
        self::assertSame(10000, $storedFirst->getAmountMinor());
        self::assertSame([$seatId => 10000], $this->breakdown($storedFirst));
        self::assertTrue($second->isOffered());
    }

    #[TestDox('База учитывает не больше одного успешного платежа на группу')]
    public function testOnlyOneAccountedSuccessPerGroupIsStored(): void
    {
        [$groupId, $seatId] = $this->seedPaidGroup();
        $first = $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]]);
        $first->releaseOffer(new \DateTimeImmutable('2026-11-30 09:05:00+00'));
        $this->em->flush();
        $second = $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]], attemptNumber: 2);

        $this->db->executeStatement(
            "UPDATE payment SET status = 'succeeded', succeeded_at = now(), accounted_at = now() WHERE id = ?",
            [$first->getId()],
        );

        $this->expectException(UniqueConstraintViolationException::class);
        $this->db->executeStatement(
            "UPDATE payment SET status = 'succeeded', succeeded_at = now(), accounted_at = now() WHERE id = ?",
            [$second->getId()],
        );
    }

    #[TestDox('Раннее уведомление сохраняется без связи с платежом, хранит точное тело и связывается позже')]
    public function testEarlyNotificationIsStoredWithoutPaymentAndKeepsRawBody(): void
    {
        [$groupId, $seatId] = $this->seedPaidGroup();
        $payment = $this->offerAttempt($groupId, [['id' => $seatId, 'price' => 10000]]);

        $earlyBody = '{"id":"event-early","type":"notification","event":"payment.succeeded","object":{"id":"gw-early","status":"succeeded","amount":{"value":"100.00","currency":"RUB"},"captured_at":"2026-11-30T09:10:00.123Z"}}';
        $early = $this->newWebhook(
            eventType: PaymentWebhookEventType::PaymentSucceeded,
            gatewayEventId: 'event-early-'.$this->sourceId,
            gatewayPaymentId: 'gw-early-'.$this->sourceId,
            gatewayRefundId: null,
            rawBody: $earlyBody,
        );
        $refundBody = '{"id":"event-refund","type":"notification","event":"refund.succeeded","object":{"id":"refund-1","payment_id":"gw-early","status":"succeeded","amount":{"value":"100.00","currency":"RUB"}}}';
        $refund = $this->newWebhook(
            eventType: PaymentWebhookEventType::RefundSucceeded,
            gatewayEventId: 'event-refund-'.$this->sourceId,
            gatewayPaymentId: 'gw-early-'.$this->sourceId,
            gatewayRefundId: 'refund-1-'.$this->sourceId,
            rawBody: $refundBody,
        );
        $this->em->persist($early);
        $this->em->persist($refund);
        $this->em->flush();

        self::assertNull($this->db->fetchOne('SELECT payment_id FROM payment_webhook WHERE id = ?', [$early->getId()]));
        $this->em->clear();
        $storedEarly = $this->em->find(PaymentWebhook::class, $early->getId());
        self::assertInstanceOf(PaymentWebhook::class, $storedEarly);
        self::assertNull($storedEarly->getPayment());
        self::assertSame($earlyBody, $storedEarly->getRawBody());
        self::assertSame(hash('sha256', $earlyBody), $storedEarly->getPayloadHash());
        self::assertSame(PaymentWebhookStatus::Received, $storedEarly->getProcessingStatus());
        self::assertSame(PaymentWebhookEventType::PaymentSucceeded, $storedEarly->getEventType());
        self::assertSame('2026-11-30 09:00:00', $storedEarly->getReceivedAt()->format('Y-m-d H:i:s'));

        $storedRefund = $this->em->find(PaymentWebhook::class, $refund->getId());
        self::assertInstanceOf(PaymentWebhook::class, $storedRefund);
        self::assertNull($storedRefund->getPayment());
        self::assertSame('refund-1-'.$this->sourceId, $storedRefund->getGatewayRefundId());
        self::assertSame($refundBody, $storedRefund->getRawBody());

        // The attempt was detached by the reload above; association works with
        // the managed instance, exactly as a later processing step would do it.
        $managedPayment = $this->em->find(Payment::class, $payment->getId());
        self::assertInstanceOf(Payment::class, $managedPayment);
        $storedEarly->associatePayment($managedPayment);
        $this->em->flush();
        $this->em->clear();
        $associated = $this->em->find(PaymentWebhook::class, $early->getId());
        self::assertInstanceOf(PaymentWebhook::class, $associated);
        self::assertSame($payment->getId(), $associated->getPayment()?->getId());
    }

    #[TestDox('Повторная доставка с тем же идентификатором уведомления отклоняется базой')]
    public function testDuplicateNotificationIdIsRejected(): void
    {
        $eventId = 'event-duplicate-'.$this->sourceId;
        $first = $this->newWebhook(
            eventType: PaymentWebhookEventType::PaymentCanceled,
            gatewayEventId: $eventId,
            gatewayPaymentId: 'gw-duplicate-'.$this->sourceId,
            gatewayRefundId: null,
            rawBody: '{"id":"'.$eventId.'","event":"payment.canceled"}',
        );
        $this->em->persist($first);
        $this->em->flush();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->persist($this->newWebhook(
            eventType: PaymentWebhookEventType::PaymentCanceled,
            gatewayEventId: $eventId,
            gatewayPaymentId: 'gw-duplicate-'.$this->sourceId,
            gatewayRefundId: null,
            rawBody: '{"id":"'.$eventId.'","event":"payment.canceled","copy":"duplicate"}',
        ));
        $this->em->flush();
    }

    #[TestDox('Расширяющая миграция сохраняет заявки, историю, места и исходный срок и добавляет платёжные таблицы')]
    public function testAdditiveMigrationKeepsExistingRegistrationsAndHoldDeadlines(): void
    {
        $schema = 'payment_migration_'.bin2hex(random_bytes(8));
        $this->db->executeStatement('CREATE SCHEMA '.$schema);
        $this->db->executeStatement('SET LOCAL search_path TO '.$schema);

        $this->migrateTo(Version20261129200715::class);

        $sourceId = 'payment-migration-'.bin2hex(random_bytes(4));
        $this->seedEvent($sourceId, [
            'startsAt' => '2026-12-10 18:00:00+00',
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
        ]);
        $author = $this->seedUser('payment-migration-author@example.org');
        $groupId = $this->seedLegacyGroup($sourceId, $author);
        $this->db->executeStatement(
            "UPDATE registration_group SET hold_expires_at = '2026-11-30 09:15:00+00' WHERE id = ?",
            [$groupId],
        );
        $seatId = $this->seedSeat($sourceId, 'payment-migration-guest@example.org', $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => '2026-11-30 09:00:00+00',
            'holdExpiresAt' => '2026-11-30 09:15:00+00',
            'groupId' => $groupId,
        ]);
        $this->db->executeStatement(
            "UPDATE registration SET price_amount_minor = 250000, price_currency = 'RUB' WHERE id = ?",
            [$seatId],
        );
        $this->db->executeStatement(
            "INSERT INTO registration_history (id, registration_id, from_status, to_status, actor_id, occurred_at)
             VALUES (gen_random_uuid(), ?, NULL, 'pending_payment', ?, '2026-11-30 09:00:00+00')",
            [$seatId, $author],
        );

        $registrationBefore = $this->db->fetchAllAssociative('SELECT * FROM registration WHERE event_id = ? ORDER BY id', [$sourceId]);
        $historyBefore = $this->db->fetchAllAssociative('SELECT * FROM registration_history WHERE registration_id = ? ORDER BY id', [$seatId]);
        $groupBefore = $this->db->fetchAssociative(
            'SELECT id, event_id, created_by, hold_expires_at, created_at FROM registration_group WHERE id = ?',
            [$groupId],
        );

        $this->migrateTo(Version20261129212741::class);

        self::assertSame($registrationBefore, $this->db->fetchAllAssociative('SELECT * FROM registration WHERE event_id = ? ORDER BY id', [$sourceId]));
        self::assertSame($historyBefore, $this->db->fetchAllAssociative('SELECT * FROM registration_history WHERE registration_id = ? ORDER BY id', [$seatId]));
        self::assertSame($groupBefore, $this->db->fetchAssociative(
            'SELECT id, event_id, created_by, hold_expires_at, created_at FROM registration_group WHERE id = ?',
            [$groupId],
        ));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$groupId]));
        self::assertSame('2026-11-30 09:15:00', $this->db->fetchOne(
            "SELECT to_char(hold_expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM registration_group WHERE id = ?",
            [$groupId],
        ));
        self::assertSame('2026-11-30 09:15:00', $this->db->fetchOne(
            "SELECT to_char(hold_expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM registration WHERE id = ?",
            [$seatId],
        ));

        foreach (['payment', 'payment_breakdown', 'payment_webhook'] as $table) {
            self::assertNotNull(
                $this->db->fetchOne('SELECT to_regclass(?)', [$schema.'.'.$table]),
                'Таблица '.$table.' создана',
            );
        }
        self::assertSame('bytea', $this->columnType('payment', 'request_body', $schema));
        self::assertSame('bytea', $this->columnType('payment_webhook', 'raw_body', $schema));
        self::assertSame(6, (int) $this->db->fetchOne(
            "SELECT datetime_precision FROM information_schema.columns
             WHERE table_schema = ? AND table_name = 'payment' AND column_name = 'captured_at'",
            [$schema],
        ));
    }

    /**
     * @param list<array{id: string, price: int}> $seats
     */
    private function offerAttempt(
        string $groupId,
        array $seats,
        int $attemptNumber = 1,
        int $version = 1,
        ?string $idempotencyKey = null,
        ?string $body = null,
    ): Payment {
        $lines = [];
        foreach ($seats as $seat) {
            $lines[] = [
                'id' => $this->newId(),
                'registration' => $this->em->getReference(Registration::class, $seat['id']),
                'amountMinor' => $seat['price'],
            ];
        }
        $payment = Payment::offer(
            $this->newId(),
            $this->em->getReference(RegistrationGroup::class, $groupId),
            $version,
            $attemptNumber,
            new \DateTimeImmutable('2026-11-30 09:15:00+00'),
            'RUB',
            $idempotencyKey ?? 'attempt-'.$attemptNumber.'-'.$this->sourceId,
            $body ?? '{"amount":{"value":"100.00","currency":"RUB"},"metadata":{"group_id":"'.$groupId.'"}}',
            $lines,
            new \DateTimeImmutable('2026-11-30 09:00:00+00'),
        );
        $this->em->persist($payment);
        $this->em->flush();

        return $payment;
    }

    private function newWebhook(
        PaymentWebhookEventType $eventType,
        string $gatewayEventId,
        string $gatewayPaymentId,
        ?string $gatewayRefundId,
        string $rawBody,
    ): PaymentWebhook {
        return new PaymentWebhook(
            $this->newId(),
            $eventType,
            $gatewayEventId,
            $gatewayPaymentId,
            $gatewayRefundId,
            hash('sha256', $rawBody),
            $rawBody,
            new \DateTimeImmutable('2026-11-30 09:00:00+00'),
        );
    }

    /** @return array{0: string, 1: string, 2?: string} */
    private function seedPaidGroup(int $seats = 1): array
    {
        $this->seedEvent($this->sourceId, ['priceAmountMinor' => 10000, 'priceCurrency' => 'RUB']);
        $groupId = $this->seedGroup($this->sourceId, $this->authorId());
        $this->db->executeStatement(
            "UPDATE registration_group SET hold_expires_at = '2026-11-30 09:15:00+00' WHERE id = ?",
            [$groupId],
        );
        $seatIds = [];
        for ($i = 1; $i <= $seats; ++$i) {
            $seatIds[] = $this->seedSeat($this->sourceId, 'payment-seat-'.$i.'-'.$this->sourceId.'@example.org', $this->authorId(), [
                'status' => 'pending_payment',
                'holdCreatedAt' => '2026-11-30 09:00:00+00',
                'holdExpiresAt' => '2026-11-30 09:15:00+00',
                'groupId' => $groupId,
            ]);
        }

        return [$groupId, ...$seatIds];
    }

    private function authorId(): string
    {
        return $this->seedUser('payment-author-'.$this->sourceId.'@example.org');
    }

    private function newId(): string
    {
        return (string) $this->db->fetchOne('SELECT gen_random_uuid()');
    }

    /** @return array<string, int> seat id => stored price */
    private function breakdown(Payment $payment): array
    {
        $prices = [];
        foreach ($payment->getBreakdown() as $line) {
            $prices[$line->getRegistration()->getId()] = $line->getPriceAmountMinor();
        }

        return $prices;
    }

    private function columnType(string $table, string $column, string $schema = 'public'): ?string
    {
        return $this->db->fetchOne(
            'SELECT data_type FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name = ?',
            [$schema, $table, $column],
        ) ?: null;
    }

    private function migrateTo(string $version): void
    {
        $factory = DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations_paths' => ['DoctrineMigrations' => self::$kernel->getProjectDir().'/migrations']]),
            new ExistingConnection($this->db),
        );
        $tester = new CommandTester(new MigrateCommand($factory));
        $status = $tester->execute(
            ['version' => $version],
            ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_DEBUG],
        );
        self::assertSame(0, $status, $tester->getDisplay());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\Entity\Payment;
use App\Payment\PaymentStatus;
use App\Payment\RefundIntentResult;
use App\Payment\RefundReason;
use App\Payment\RefundRejected;
use App\Payment\RefundRequest;
use App\Payment\RefundScope;
use App\Payment\RefundStatus;
use App\Payment\ReserveRefundIntent;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261129222550;
use DoctrineMigrations\Version20261130130113;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;


#[TestDox('Намерения возврата по списанному платежу')]
final class RefundIntentTest extends KernelTestCase
{
    use RegistrationFixtures;

    private EntityManagerInterface $em;
    private string $sourceId;

    /** @var list<string> */
    private array $eventSourceIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->sourceId = 'refund-'.bin2hex(random_bytes(6));
        $this->eventSourceIds = [];
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        $this->purge();
        self::ensureKernelShutdown();
    }

    #[TestDox('Намерение хранит основание, долю, снимок платежа, ключ и точное тело POST, а равные суммы различаются долей')]
    public function testIntentKeepsBasisShareSnapshotAndExactBody(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000, 10000], 'gw-refund-'.bin2hex(random_bytes(4)));

        $first = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);
        $second = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[1], 10000);

        self::assertTrue($first->created);
        self::assertTrue($second->created);
        self::assertNotSame($first->refund->getId(), $second->refund->getId());
        self::assertSame(10000, $first->refund->getAmountMinor());
        self::assertSame(10000, $second->refund->getAmountMinor(), 'Две независимые доли с равной суммой не смешиваются');
        self::assertSame(RefundScope::Seat, $first->refund->getScope());
        self::assertSame(RefundReason::CancelledShare, $first->refund->getReason());
        self::assertSame($paymentId, $first->refund->getPayment()->getId());
        self::assertSame($seats[0], $first->refund->getRegistration()?->getId());
        self::assertSame('cancelled_share:'.$seats[0], $first->refund->getShareKey());
        self::assertSame('cancelled_share:'.$seats[1], $second->refund->getShareKey());
        self::assertNotSame($first->refund->getIdempotencyKey(), $second->refund->getIdempotencyKey());
        self::assertSame('RUB', $first->refund->getCurrency());
        self::assertSame(RefundStatus::Reserved, $first->refund->getStatus());
        self::assertNull($first->refund->getGatewayRefundId());
        self::assertSame(
            '2026-11-30 08:59:00.123456',
            $first->refund->getCapturedAt()->format('Y-m-d H:i:s.u'),
            'Снимок времени списания сохраняет микросекунды',
        );

        $stored = $this->db->fetchAssociative(
            "SELECT scope, reason, share_key, amount_minor::text AS amount_minor, currency,
                    idempotency_key, convert_from(request_body, 'UTF8') AS request_body, status
             FROM refund WHERE id = ?",
            [$first->refund->getId()],
        );
        self::assertIsArray($stored);
        self::assertSame('seat', $stored['scope']);
        self::assertSame('cancelled_share', $stored['reason']);
        self::assertSame('cancelled_share:'.$seats[0], $stored['share_key']);
        self::assertSame('10000', $stored['amount_minor']);
        self::assertSame('RUB', $stored['currency']);
        self::assertSame('reserved', $stored['status']);
        self::assertSame(
            '{"payment_id":"'.$first->refund->getPayment()->getGatewayPaymentId().'","amount":{"value":"100.00","currency":"RUB"},"description":"Возврат за отменённое место"}',
            $stored['request_body'],
            'Точные байты будущего POST возврата сохранены',
        );
        self::assertSame('eh-r-'.substr(hash('sha256', $paymentId.'|cancelled_share:'.$seats[0]), 0, 40), $stored['idempotency_key']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
    }

    #[TestDox('Повтор доли возвращает прежнее намерение с теми же ключом и телом, не создавая второй возврат')]
    public function testRetryReturnsSameIntentAndReusesKeyAndBody(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000], 'gw-retry-'.bin2hex(random_bytes(4)));
        $first = $this->reserve($paymentId, RefundReason::LateCaptureUnrestored, $seats[0], 10000);
        $storedKey = $first->refund->getIdempotencyKey();
        $storedBody = $first->refund->getRequestBody();

        // Перезапуск процесса: менеджер перечитывает состояние из базы.
        $this->em->clear();
        $second = $this->reserve($paymentId, RefundReason::LateCaptureUnrestored, $seats[0], 10000);

        self::assertFalse($second->created);
        self::assertSame($first->refund->getId(), $second->refund->getId());
        self::assertSame($storedKey, $second->refund->getIdempotencyKey());
        self::assertSame($storedBody, $second->refund->getRequestBody());
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame(
            $storedBody,
            $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM refund WHERE id = ?", [$first->refund->getId()]),
            'Тело POST не пересобирается при повторе',
        );

        try {
            $this->reserve($paymentId, RefundReason::LateCaptureUnrestored, $seats[0], 9000);
            self::fail('Повтор доли с другой суммой должен быть отклонён.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_share_amount_conflict', $rejection->reason);
        }
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
    }

    #[TestDox('Конкурирующие запросы не назначают два возврата по одной доле')]
    public function testConcurrentReservationsOfOneShareAssignSingleRefund(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000], 'gw-race-'.bin2hex(random_bytes(4)));

        // Блокировка мероприятия удерживается, поэтому оба процесса ждут её
        // снятия и стартуют из одной точки.
        $this->db->beginTransaction();
        $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$this->sourceId]);

        $inputs = [];
        $processes = [];
        try {
            foreach ([1, 2] as $index) {
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/refund-intent-race.php', $paymentId, RefundReason::LateCaptureUnrestored->value, $seats[0], '10000'],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'REFUND_RACE_NAME' => 'refund-race-'.$index],
                    $input,
                    60,
                );
                $inputs[] = $input;
                $processes[] = $process;
                $process->start();
            }
            foreach ($processes as $process) {
                self::assertTrue(
                    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')),
                    $process->getErrorOutput(),
                );
            }
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }
            // Оба процесса должны действительно ждать блокировку мероприятия,
            // иначе проверка не доказывает конкуренцию.
            $until = microtime(true) + 10;
            $waiting = 0;
            do {
                foreach ($processes as $process) {
                    $process->isRunning();
                }
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne(
                    "SELECT count(*) FROM pg_stat_activity
                     WHERE application_name IN ('refund-race-1', 'refund-race-2') AND wait_event_type = 'Lock'",
                );
                if (2 === $waiting) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $until);
            self::assertSame(2, $waiting, 'Оба процесса ждут одну блокировку мероприятия: '.implode(' | ', array_map(
                static fn (Process $process): string => $process->getOutput().' '.$process->getErrorOutput(),
                $processes,
            )));
            $this->db->commit();

            $outputs = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $outputs[] = trim($process->getOutput());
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

        $ids = [];
        $created = 0;
        foreach ($outputs as $output) {
            self::assertSame(1, preg_match('/OK:([0-9a-f-]{36}):(created|existing)/', $output, $matches), json_encode($outputs));
            $ids[] = $matches[1];
            $created += 'created' === $matches[2] ? 1 : 0;
        }
        self::assertSame([$ids[0]], array_unique($ids), 'Оба процесса получили одно намерение: '.json_encode($outputs));
        self::assertSame(1, $created, 'Строка создана ровно один раз: '.json_encode($outputs));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame(
            $seats[0],
            $this->db->fetchOne('SELECT registration_id::text FROM refund WHERE payment_id = ?', [$paymentId]),
        );
    }

    #[TestDox('Сумма назначенных и выполненных возвратов не превышает списанного платежа')]
    public function testAssignedAndCompletedRefundsCannotExceedCapturedAmount(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([6000, 4000], 'gw-bound-'.bin2hex(random_bytes(4)));

        $first = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 6000);
        // Выполненный возврат учитывается так же, как назначенный.
        $this->db->executeStatement("UPDATE refund SET status = 'succeeded' WHERE id = ?", [$first->refund->getId()]);
        $this->em->clear();

        $second = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[1], 4000);
        self::assertTrue($second->created);
        self::assertSame(10000, $this->committed($paymentId));

        try {
            // Вторая операция по той же доле с другим основанием: списанный
            // платёж уже распределён целиком, а доля места — тем более.
            $this->reserve($paymentId, RefundReason::LateCaptureUnrestored, $seats[0], 6000);
            self::fail('Повторный возврат той же доли должен быть отклонён.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_amount_exceeds_seat_share', $rejection->reason);
        }

        try {
            $this->reserve($paymentId, RefundReason::LateCaptureUnrestored, $seats[1], 4001);
            self::fail('Возврат больше списанной доли должен быть отклонён.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_amount_exceeds_share', $rejection->reason);
        }

        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame(10000, $this->committed($paymentId));
    }

    #[TestDox('Второе основание не возвращает ту же долю повторно, пока в платеже остаётся место')]
    public function testSecondReasonForSameSeatCannotRefundItAgainWhilePaymentHasRoom(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000, 10000], 'gw-seat-'.bin2hex(random_bytes(4)));

        $first = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);
        self::assertTrue($first->created);
        self::assertSame(10000, $this->committed($paymentId));
        $paymentAmount = (int) $this->db->fetchOne('SELECT amount_minor::text FROM payment WHERE id = ?', [$paymentId]);
        self::assertSame(20000, $paymentAmount, 'Списание 200.00 оплачено двумя местами');
        self::assertSame(10000, $paymentAmount - $this->committed($paymentId), 'В платеже ещё остаётся 100.00 свободных');

        try {
            // Доля места списана один раз: второе основание не возвращает её повторно.
            $this->reserve($paymentId, RefundReason::LateCaptureUnrestored, $seats[0], 10000);
            self::fail('Второй возврат той же доли не должен назначаться.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_amount_exceeds_seat_share', $rejection->reason);
        }

        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame(10000, $this->committed($paymentId));
        // Соседнее место по-прежнему возвращается в пределах своей доли.
        $other = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[1], 10000);
        self::assertTrue($other->created);
        self::assertSame(20000, $this->committed($paymentId));
    }

    #[TestDox('Полный возврат платежа не пересекается с возвратами долей и равен списанной сумме')]
    public function testWholePaymentRefundExcludesSeatSharesAndMustCoverThePayment(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000, 10000], 'gw-whole-'.bin2hex(random_bytes(4)));

        try {
            $this->reserve($paymentId, RefundReason::ExcessPayment, null, 10000);
            self::fail('Полный возврат обязан равняться списанной сумме платежа.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_whole_payment_amount_mismatch', $rejection->reason);
        }

        $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);
        try {
            $this->reserve($paymentId, RefundReason::ExcessPayment, null, 20000);
            self::fail('Полный возврат не может сложиться с уже назначенным возвратом доли.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_whole_payment_overlaps_assigned', $rejection->reason);
        }

        [$otherPaymentId] = $this->capturedPayment([10000, 10000], 'gw-whole-clean-'.bin2hex(random_bytes(4)), PaymentStatus::Succeeded, 'clean');
        $whole = $this->reserve($otherPaymentId, RefundReason::ExcessPayment, null, 20000);
        self::assertTrue($whole->created);
        self::assertSame(RefundScope::Payment, $whole->refund->getScope());
        self::assertNull($whole->refund->getRegistration());
        self::assertSame('excess_payment:payment', $whole->refund->getShareKey());

        try {
            $seat = (string) $this->db->fetchOne('SELECT registration_id::text FROM payment_breakdown WHERE payment_id = ? LIMIT 1', [$otherPaymentId]);
            $this->reserve($otherPaymentId, RefundReason::CancelledShare, $seat, 10000);
            self::fail('Отдельный возврат доли несовместим с полным возвратом платежа.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_share_excluded_by_whole_payment', $rejection->reason);
        }

        try {
            $this->reserve($otherPaymentId, RefundReason::CaptureAfterStart, null, 20000);
            self::fail('Второй полный возврат того же платежа не создаётся.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_whole_payment_overlaps_assigned', $rejection->reason);
        }
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$otherPaymentId]));
    }

    #[TestDox('Откат транзакции вызывающего не оставляет частичного решения, а ключ намерения остаётся прежним')]
    public function testRollbackLeavesNoPartialRefundDecision(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000, 10000], 'gw-rollback-'.bin2hex(random_bytes(4)));

        $this->db->beginTransaction();
        $expectedKey = 'eh-r-'.substr(hash('sha256', $paymentId.'|cancelled_share:'.$seats[0]), 0, 40);
        $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);

        self::assertTrue($this->db->isTransactionActive(), 'Сценарий не фиксирует чужую транзакцию');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));

        try {
            $this->reserve($paymentId, RefundReason::CancelledShare, $seats[1], 20000);
            self::fail('Возврат больше списанной доли должен быть отклонён.');
        } catch (RefundRejected $rejection) {
            self::assertSame('refund_amount_exceeds_share', $rejection->reason);
        }

        $this->db->rollBack();
        $this->em->clear();

        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Откат не оставляет намерения');

        // Повтор после отката создаёт намерение с тем же устойчивым ключом.
        $again = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);
        self::assertTrue($again->created);
        self::assertSame($expectedKey, $again->refund->getIdempotencyKey());
    }

    #[TestDox('Несписанный платёж и несовпадающая доля отклоняются без создания возврата')]
    public function testUncapturedPaymentAndMismatchedShareAreRejected(): void
    {
        [$pendingId, $pendingSeats] = $this->capturedPayment([10000], 'gw-pending-'.bin2hex(random_bytes(4)), PaymentStatus::Pending);
        [$paymentId, $seats] = $this->capturedPayment([10000], 'gw-captured-'.bin2hex(random_bytes(4)), PaymentStatus::Succeeded, 'captured');

        foreach ([
            ['refund_payment_not_captured', new RefundRequest($pendingId, RefundReason::CancelledShare, $pendingSeats[0], 10000)],
            ['refund_payment_not_found', new RefundRequest('00000000-0000-0000-0000-000000000000', RefundReason::CancelledShare, $seats[0], 10000)],
            ['refund_scope_mismatch', new RefundRequest($paymentId, RefundReason::LateCaptureUnrestored, null, 10000)],
            ['refund_scope_mismatch', new RefundRequest($paymentId, RefundReason::ExcessPayment, $seats[0], 10000)],
            ['refund_invalid_amount', new RefundRequest($paymentId, RefundReason::CancelledShare, $seats[0], 0)],
            ['refund_amount_exceeds_share', new RefundRequest($paymentId, RefundReason::CancelledShare, $seats[0], 10001)],
            ['refund_share_not_in_payment', new RefundRequest($paymentId, RefundReason::CancelledShare, $pendingSeats[0], 10000)],
        ] as [$expected, $request]) {
            try {
                self::getContainer()->get(ReserveRefundIntent::class)->reserve($request);
                self::fail('Ожидался отказ '.$expected);
            } catch (RefundRejected $rejection) {
                self::assertSame($expected, $rejection->reason);
            }
        }

        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id IN (?, ?)', [$paymentId, $pendingId]));
        self::assertSame(0, $this->committed($paymentId));
        self::assertSame(0, $this->committed($pendingId));
    }

    #[TestDox('Незафиксированные изменения платежа вызывающего сохраняются, а их откат убирает списание, учёт и возврат вместе')]
    public function testCallerPendingPaymentChangesSurviveReservationAndRollBackTogether(): void
    {
        $gatewayPaymentId = 'gw-caller-'.bin2hex(random_bytes(4));
        [$paymentId, $seats] = $this->capturedPayment([10000, 10000], $gatewayPaymentId, PaymentStatus::Pending);

        $this->db->beginTransaction();
        $this->em->clear();
        $payment = $this->em->find(Payment::class, $paymentId);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertSame(PaymentStatus::Pending, $payment->getStatus());

        // Вызывающий фиксирует списание и учёт успеха в своей транзакции, но ещё
        // не сбрасывает их в базу.
        $payment->applySignedSuccess(
            $gatewayPaymentId,
            new \DateTimeImmutable('2026-11-30 08:59:00.123456+00'),
            new \DateTimeImmutable('2026-11-30 09:00:30+00'),
            new \DateTimeImmutable('2026-11-30 09:01:00+00'),
        );
        $payment->markAccounted(new \DateTimeImmutable('2026-11-30 09:01:00+00'));
        $accountedAt = $payment->getAccountedAt();

        $result = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);

        self::assertTrue($result->created);
        self::assertTrue($this->db->isTransactionActive(), 'Сценарий не фиксирует чужую транзакцию');
        self::assertSame(PaymentStatus::Succeeded, $payment->getStatus(), 'Незафиксированное списание сохранено в сущности');
        self::assertSame($accountedAt, $payment->getAccountedAt(), 'Незафиксированный учёт успеха сохранён');
        self::assertSame('succeeded', $this->db->fetchOne('SELECT status FROM payment WHERE id = ?', [$paymentId]));
        self::assertNotNull($this->db->fetchOne('SELECT accounted_at FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]));

        $this->db->rollBack();
        $this->em->clear();

        self::assertSame('pending', $this->db->fetchOne('SELECT status FROM payment WHERE id = ?', [$paymentId]));
        self::assertNull($this->db->fetchOne('SELECT accounted_at FROM payment WHERE id = ?', [$paymentId]));
        self::assertNull($this->db->fetchOne('SELECT captured_at FROM payment WHERE id = ?', [$paymentId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]), 'Откат не оставляет ни возврата, ни решения по платежу');
    }

    #[TestDox('Отдельный вызов перечитывает зафиксированное списание, если платёж уже был в identity map')]
    public function testStandaloneReservationRefreshesCommittedCaptureOfCachedPayment(): void
    {
        [$paymentId, $seats] = $this->capturedPayment([10000], 'gw-late-'.bin2hex(random_bytes(4)), PaymentStatus::Pending);
        $gatewayPaymentId = 'gw-committed-'.bin2hex(random_bytes(4));

        // Сущность уже загружена менеджером в состоянии pending.
        $cached = $this->em->find(Payment::class, $paymentId);
        self::assertInstanceOf(Payment::class, $cached);
        self::assertSame(PaymentStatus::Pending, $cached->getStatus());

        // Другой процесс фиксирует списание; этот менеджер об этом не знает.
        $this->db->executeStatement(
            "UPDATE payment SET status = 'succeeded', captured_at = '2026-11-30 08:59:00.123456+00',
                    gateway_payment_id = ?, succeeded_at = '2026-11-30 09:01:00+00' WHERE id = ?",
            [$gatewayPaymentId, $paymentId],
        );
        self::assertSame('succeeded', $this->db->fetchOne('SELECT status FROM payment WHERE id = ?', [$paymentId]));

        $result = $this->reserve($paymentId, RefundReason::CancelledShare, $seats[0], 10000);

        self::assertTrue($result->created);
        self::assertSame(PaymentStatus::Succeeded, $cached->getStatus(), 'Сущность перечитана под блокировкой');
        self::assertSame($gatewayPaymentId, $cached->getGatewayPaymentId());
        self::assertSame(
            '2026-11-30 08:59:00.123456',
            $result->refund->getCapturedAt()->format('Y-m-d H:i:s.u'),
            'Снимок возврата взят из зафиксированного списания',
        );
        self::assertStringContainsString(
            '"payment_id":"'.$gatewayPaymentId.'"',
            (string) $this->db->fetchOne("SELECT convert_from(request_body, 'UTF8') FROM refund WHERE id = ?", [$result->refund->getId()]),
            'Тело POST собрано по зафиксированным данным платежа',
        );
    }

    #[TestDox('Расширяющая миграция добавляет таблицу возвратов, сохраняя платёжные таблицы и их строки')]
    public function testAdditiveMigrationAddsRefundTable(): void
    {
        $schema = 'refund_migration_'.bin2hex(random_bytes(8));
        $this->db->beginTransaction();
        $this->db->executeStatement('CREATE SCHEMA '.$schema);
        $this->db->executeStatement('SET LOCAL search_path TO '.$schema);

        $this->migrateTo(Version20261129222550::class);
        self::assertNull($this->db->fetchOne('SELECT to_regclass(?)', [$schema.'.refund']), 'До миграции таблицы возвратов нет');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment'));

        $this->migrateTo(Version20261130130113::class);

        self::assertNotNull($this->db->fetchOne('SELECT to_regclass(?)', [$schema.'.refund']), 'Таблица refund создана');
        self::assertSame('bytea', $this->db->fetchOne(
            'SELECT data_type FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name = ?',
            [$schema, 'refund', 'request_body'],
        ));
        self::assertSame(6, (int) $this->db->fetchOne(
            'SELECT datetime_precision FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name = ?',
            [$schema, 'refund', 'captured_at'],
        ));
        $indexes = $this->db->fetchFirstColumn(
            'SELECT indexname FROM pg_indexes WHERE schemaname = ? AND tablename = ? ORDER BY indexname',
            [$schema, 'refund'],
        );
        foreach (['uniq_refund_share', 'uniq_refund_idempotency_key', 'uniq_refund_gateway_id', 'idx_refund_payment_status', 'idx_refund_registration'] as $index) {
            self::assertContains($index, $indexes, 'Индекс '.$index.' создан');
        }
        $checks = $this->db->fetchFirstColumn(
            "SELECT c.conname FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid
             WHERE t.relname = 'refund' AND c.contype = 'c'
               AND t.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = ?)
             ORDER BY c.conname",
            [$schema],
        );
        foreach ([
            'refund_status_check', 'refund_scope_check', 'refund_reason_check', 'refund_amount_check',
            'refund_currency_check', 'refund_idempotency_key_check', 'refund_share_key_check', 'refund_scope_share_check',
        ] as $check) {
            self::assertContains($check, $checks, 'Проверка '.$check.' создана');
        }
        $foreignKeys = $this->db->fetchFirstColumn(
            "SELECT c.conname FROM pg_constraint c JOIN pg_class t ON t.oid = c.conrelid
             WHERE t.relname = 'refund' AND c.contype = 'f'
               AND t.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = ?)
             ORDER BY c.conname",
            [$schema],
        );
        self::assertSame(['fk_refund_payment', 'fk_refund_registration'], $foreignKeys);
        // Платёжные таблицы и их строки миграция не меняет.
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM payment'));
        self::assertNotNull($this->db->fetchOne('SELECT to_regclass(?)', [$schema.'.payment_breakdown']));

        $this->db->rollBack();
    }

    /**
     * Создаёт списанный платёж с неизменяемой разбивкой по местам.
     *
     * @param list<int> $seatAmounts
     *
     * @return array{0: string, 1: list<string>} идентификатор платежа и мест
     */
    private function capturedPayment(
        array $seatAmounts,
        string $gatewayPaymentId,
        PaymentStatus $status = PaymentStatus::Succeeded,
        string $eventSuffix = '',
    ): array {
        $sourceId = '' === $eventSuffix ? $this->sourceId : $this->sourceId.'-'.$eventSuffix;
        $this->eventSourceIds[] = $sourceId;
        $this->seedEvent($sourceId, ['priceAmountMinor' => 10000, 'priceCurrency' => 'RUB']);
        $author = $this->seedUser($sourceId.'-author@example.org');
        $groupId = $this->seedGroup($sourceId, $author);

        $seatIds = [];
        $lines = [];
        foreach ($seatAmounts as $index => $amountMinor) {
            $seatId = $this->seedSeat($sourceId, $sourceId.'-seat-'.$index.'@example.org', $author, ['groupId' => $groupId]);
            $this->db->executeStatement(
                'UPDATE registration SET price_amount_minor = ?, price_currency = ? WHERE id = ?',
                [$amountMinor, 'RUB', $seatId],
            );
            $seatIds[] = $seatId;
            $lines[] = [
                'id' => $this->newId(),
                'registration' => $this->em->getReference(Registration::class, $seatId),
                'amountMinor' => $amountMinor,
            ];
        }

        $payment = Payment::offer(
            $this->newId(),
            $this->em->getReference(RegistrationGroup::class, $groupId),
            1,
            1,
            new \DateTimeImmutable('2026-11-30 09:15:00+00'),
            'RUB',
            'attempt-'.$sourceId,
            '{"attempt":"'.$sourceId.'"}',
            $lines,
            new \DateTimeImmutable('2026-11-30 09:00:00+00'),
        );
        $this->em->persist($payment);
        $this->em->flush();
        $paymentId = $payment->getId();

        $this->db->executeStatement(
            "UPDATE payment SET status = ?, gateway_payment_id = ?, captured_at = ?, succeeded_at = ?
             WHERE id = ?",
            [
                $status->value,
                PaymentStatus::Succeeded === $status ? $gatewayPaymentId : null,
                PaymentStatus::Succeeded === $status ? '2026-11-30 08:59:00.123456+00' : null,
                PaymentStatus::Succeeded === $status ? '2026-11-30 09:01:00+00' : null,
                $paymentId,
            ],
        );
        $this->em->clear();

        return [$paymentId, $seatIds];
    }

    private function reserve(string $paymentId, RefundReason $reason, ?string $registrationId, int $amountMinor): RefundIntentResult
    {
        return self::getContainer()->get(ReserveRefundIntent::class)->reserve(
            new RefundRequest($paymentId, $reason, $registrationId, $amountMinor),
        );
    }

    private function committed(string $paymentId): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COALESCE(SUM(amount_minor), 0)::text FROM refund WHERE payment_id = ? AND status IN ('reserved', 'uncertain', 'succeeded')",
            [$paymentId],
        );
    }

    private function newId(): string
    {
        return (string) $this->db->fetchOne('SELECT gen_random_uuid()');
    }

    private function purge(): void
    {
        foreach ($this->eventSourceIds as $sourceId) {
            $paymentIds = 'SELECT p.id FROM payment p JOIN registration_group g ON g.id = p.group_id WHERE g.event_id = ?';
            $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN ('.$paymentIds.')', [$sourceId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN ('.$paymentIds.')', [$sourceId]);
            $this->db->executeStatement(
                'DELETE FROM payment WHERE group_id IN (SELECT id FROM registration_group WHERE event_id = ?)',
                [$sourceId],
            );
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$sourceId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$sourceId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$sourceId]);
        }
        $this->db->executeStatement('DELETE FROM identity_user WHERE normalized_email LIKE ?', [$this->sourceId.'%']);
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

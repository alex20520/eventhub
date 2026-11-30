<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Registration\CancellationRefundWindow;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Позднее списание и атомарное восстановление оставшихся мест')]
final class LatePaymentRestorationTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';
    private const string APPLY_COMMAND = 'app:payment:apply';
    private const int SEAT_PRICE = 9900;

    private KernelBrowser $client;
    private string $eventId = '';
    private string $authorId = '';
    private string $groupId = '';
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->eventIds as $eventId) {
            $groups = 'SELECT id FROM registration_group WHERE event_id = ?';
            $this->db->executeStatement(
                "DELETE FROM email_delivery WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                    OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
                [$eventId, $eventId],
            );
            $this->db->executeStatement('DELETE FROM payment_webhook WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM refund WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_cancellation WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_translation WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
        }
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id LIKE ?', ['wh-'.$this->eventId.'-%']);
        foreach ($this->userIds as $userId) {
            $this->db->executeStatement('DELETE FROM identity_session WHERE user_id = ?', [$userId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$userId]);
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Своевременное списание с доставкой после начала подтверждает исходную бронь')]
    public function testTimelyCaptureDeliveredAfterStartRestoresTheOriginalReservation(): void
    {
        $now = new \DateTimeImmutable();
        $startsAt = $now->modify('-2 minutes');
        $holdExpiresAt = $now->modify('-3 minutes');
        $capturedAt = $now->modify('-4 minutes');

        $this->scenario(['startsAt' => $startsAt]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $before = $this->seatRows();

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $after = $this->seatRows();
        self::assertSame(['confirmed', 'confirmed'], array_column($after, 'status'), 'Своевременное списание действует и после начала');
        self::assertSame([self::SEAT_PRICE, self::SEAT_PRICE], array_map('intval', array_column($after, 'price_amount_minor')), 'Исходные цены сохранены');
        self::assertSame(array_column($before, 'hold_created_at'), array_column($after, 'hold_created_at'), 'Факты брони не переписаны');
        self::assertSame(array_column($before, 'hold_expires_at'), array_column($after, 'hold_expires_at'), 'Новый срок не выдан');
        self::assertCount(2, array_filter(array_column($after, 'confirmed_at')));
        self::assertSame([
            ['from' => 'expired', 'to' => 'confirmed'],
            ['from' => 'expired', 'to' => 'confirmed'],
        ], $this->history());
        self::assertCount(2, $this->confirmedJobs());
        self::assertSame(1, $this->summaryJobCount());
        self::assertSame(['Анна', 'Борис'], $this->sortedSummaryNames());

        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $payment['status']);
        self::assertNotNull($payment['accounted_at']);
        self::assertSame($this->expectedUtc($capturedAt), $payment['captured_at']);

        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('processed', $accepted['processing_status']);
        self::assertSame('restored_2_seats', $accepted['result']);
        self::assertSame(0, $this->refundCount($paymentId), 'Возврат не потребовался');
    }

    /** @return iterable<string, array{bool}> */
    public static function publicationCases(): iterable
    {
        yield 'опубликованное мероприятие' => [true];
        yield 'снятое с публикации мероприятие' => [false];
    }

    #[DataProvider('publicationCases')]
    #[TestDox('Позднее списание до начала восстанавливает все оставшиеся места')]
    public function testLateCaptureRestoresAllRemainingSeatsBeforeStart(bool $published): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['published' => $published, 'startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис', 'Вера'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(['confirmed', 'confirmed', 'confirmed'], array_column($this->seatRows(), 'status'), 'Снятие с публикации не мешает восстановлению');
        self::assertCount(3, $this->history());
        self::assertCount(3, $this->confirmedJobs());
        self::assertSame(1, $this->summaryJobCount());
        self::assertNotNull($this->paymentSnapshot($paymentId)['accounted_at']);
        self::assertSame('restored_3_seats', $this->acceptedRow($notificationId)['result']);
        self::assertSame(0, $this->refundCount($paymentId));
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function captureBoundaryCases(): iterable
    {
        // [начало, срок брони, время списания, состояние мест, ожидаемый итог]
        yield 'своевременное списание, доставка после начала' => ['-2 minutes', '-3 minutes', '-4 minutes', 'expired', 'restored'];
        yield 'позднее списание до начала' => ['+1 minute', '-5 minutes', '-4 minutes', 'expired', 'restored'];
        yield 'позднее списание, обработка после начала' => ['-1 second', '-5 minutes', '-4 minutes', 'expired', 'refunded_seats'];
        yield 'списание за микросекунду до начала подтверждает действующую бронь' => ['-1 second', '+1 minute', 'start - 1 microsecond', 'pending', 'confirmed'];
        yield 'списание ровно в начало возвращается полностью' => ['-1 second', '+1 minute', 'start', 'pending', 'refunded_payment'];
        yield 'списание после начала возвращается полностью' => ['-10 minutes', '-20 minutes', '-5 minutes', 'expired', 'refunded_payment'];
    }

    #[DataProvider('captureBoundaryCases')]
    #[TestDox('Решение принимает время списания, а границы срока и начала строгие')]
    public function testCaptureInstantDecidesWithStrictBoundaries(
        string $startsAt,
        string $holdExpiresAt,
        string $capturedAt,
        string $seatState,
        string $expected,
    ): void {
        // Начало и срок — в целых секундах, чтобы микрсекундная граница была точной.
        $base = new \DateTimeImmutable();
        $base = $base->setTime((int) $base->format('H'), (int) $base->format('i'), (int) $base->format('s'));
        $starts = $base->modify($startsAt);
        $hold = $base->modify($holdExpiresAt);
        $captured = match ($capturedAt) {
            'start - 1 microsecond' => $starts->modify('-1 microsecond'),
            'start' => $starts,
            default => new \DateTimeImmutable($capturedAt),
        };

        $this->scenario(['startsAt' => $starts]);
        $seatIds = 'pending' === $seatState
            ? $this->heldSeats(['Анна', 'Борис'], $hold)
            : $this->releasedSeats(['Анна', 'Борис'], $hold);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $hold);
        $before = $this->seatRows();

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $captured);
        $this->runApply();

        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $payment['status']);
        self::assertNotNull($payment['accounted_at'], 'Списание учтено один раз');
        self::assertSame($this->expectedUtc($captured), $payment['captured_at']);

        match ($expected) {
            'confirmed', 'restored' => $this->assertRestored($before, $notificationId, $expected),
            'refunded_seats' => $this->assertSeatRefunds($paymentId, $seatIds, $before, $notificationId),
            'refunded_payment' => $this->assertWholePaymentRefund($paymentId, $before, $notificationId),
            default => self::fail('Неизвестный ожидаемый итог '.$expected),
        };
    }

    /** @return iterable<string, array{int, int, bool, int}> */
    public static function blockingRestorationCases(): iterable
    {
        // [вместимость, чужих занятых мест, тот же email, мест представителя в другой группе]
        yield 'не хватает вместимости' => [2, 1, false, 0];
        yield 'email занят другим участником' => [10, 0, true, 0];
        yield 'лимит представителя включая другую группу' => [10, 0, false, 4];
    }

    #[DataProvider('blockingRestorationCases')]
    #[TestDox('Нехватка мест, email или лимита не восстанавливает ни одно место и возвращает все доли')]
    public function testRestorationIsAllOrNone(int $capacity, int $outsiders, bool $sameEmail, int $representativeSeats): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['capacity' => $capacity, 'startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $this->seedCompetingSeats($outsiders, $sameEmail, $representativeSeats, $seatIds);
        $before = $this->seatRows();
        $outsidersBefore = $this->countSeats($this->eventId);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(['expired', 'expired'], array_column($this->seatRows(), 'status'), 'Ни одно место не восстановлено');
        self::assertSame(array_column($before, 'hold_expires_at'), array_column($this->seatRows(), 'hold_expires_at'));
        self::assertCount(0, $this->history());
        self::assertCount(0, $this->confirmedJobs(), 'Письма о подтверждении не поставлены');
        self::assertSame(0, $this->summaryJobCount());
        self::assertSame($outsidersBefore, $this->countSeats($this->eventId), 'Другие участники не вытеснены');
        self::assertNotNull($this->paymentSnapshot($paymentId)['accounted_at']);
        self::assertSame('refund_reserved_2_seats', $this->acceptedRow($notificationId)['result']);
        $this->assertRefunds($paymentId, $seatIds, 'late_capture_unrestored');
    }

    #[TestDox('Добровольно отменённые места остаются отменёнными и не мешают восстановлению остальных')]
    public function testVoluntarilyCancelledSeatsStayCancelledAndDoNotBlockTheRest(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис', 'Вера'], $holdExpiresAt);
        $cancelledId = $seatIds[0];
        $this->cancelSeat($cancelledId, new \DateTimeImmutable('-1 hour'));
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $before = $this->seatRows();

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $after = array_column($this->seatRows(), 'status', 'id');
        self::assertSame('cancelled', $after[$cancelledId], 'Отменённое место не подтверждается');
        self::assertSame('confirmed', $after[$seatIds[1]]);
        self::assertSame('confirmed', $after[$seatIds[2]]);
        self::assertSame([
            ['from' => 'expired', 'to' => 'confirmed'],
            ['from' => 'expired', 'to' => 'confirmed'],
        ], $this->history());
        self::assertCount(2, $this->confirmedJobs());
        self::assertSame(['Борис', 'Вера'], $this->sortedSummaryNames(), 'Сводка перечисляет только подтверждённые места');
        // Списание после отмены возвращает сохранённую долю отменённого места целиком.
        self::assertSame(1, $this->refundCount($paymentId), 'Доля отменённого места возвращается плательщику');
        self::assertSame('cancelled_share', (string) $this->db->fetchOne('SELECT reason FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame((string) self::SEAT_PRICE, (string) $this->db->fetchOne('SELECT amount_minor::text FROM refund WHERE payment_id = ?', [$paymentId]));
        self::assertSame('restored_2_seats_and_1_cancelled_shares', $this->acceptedRow($notificationId)['result']);
        self::assertSame(array_column($before, 'price_amount_minor'), array_column($this->seatRows(), 'price_amount_minor'));
    }

    #[TestDox('Повтор успеха не создаёт вторых подтверждений, возвратов и писем')]
    public function testRepeatedSuccessKeepsSingleRestorationAndRefundSet(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['capacity' => 1, 'startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $this->seedCompetingSeats(1, false, 0, $seatIds);

        $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();
        $payment = $this->paymentSnapshot($paymentId);
        $seats = $this->seatRows();
        $refunds = $this->refunds($paymentId);
        $jobs = $this->jobs();
        self::assertCount(2, $refunds);

        $repeatId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame($payment, $this->paymentSnapshot($paymentId), 'Попытка не переписана');
        self::assertSame($seats, $this->seatRows(), 'Места не изменены');
        self::assertSame($refunds, $this->refunds($paymentId), 'Вторых возвратов нет');
        self::assertSame($jobs, $this->jobs(), 'Вторых писем нет');
        self::assertCount(0, $this->history());
        $accepted = $this->acceptedRow($repeatId);
        self::assertSame('processed', $accepted['processing_status']);
        self::assertSame('already_accounted', $accepted['result']);
    }

    #[TestDox('Откат не оставляет первого возврата, учёта и решения inbox')]
    public function testRollbackLeavesNoPartialRefundDecision(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['capacity' => 1, 'startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $this->seedCompetingSeats(1, false, 0, $seatIds);
        $before = $this->paymentSnapshot($paymentId);

        // Второй возврат группы не проходит: откат обязан убрать и первый.
        $probe = 'pay21_rollback_'.bin2hex(random_bytes(6));
        $paymentLiteral = $this->db->quote($paymentId);
        $this->db->executeStatement(
            'CREATE FUNCTION '.$probe.'() RETURNS trigger LANGUAGE plpgsql AS $probe$'
            .' BEGIN IF NEW.payment_id = '.$paymentLiteral.' AND (SELECT count(*) FROM refund WHERE payment_id = NEW.payment_id) >= 1 THEN RAISE EXCEPTION \'task 2.1 second refund probe\'; END IF; RETURN NEW; END $probe$',
        );
        try {
            $this->db->executeStatement('CREATE TRIGGER '.$probe.' BEFORE INSERT ON refund FOR EACH ROW EXECUTE FUNCTION '.$probe.'()');
            $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
            [$exitCode, $output] = $this->runApply();
        } finally {
            $this->db->executeStatement('DROP TRIGGER IF EXISTS '.$probe.' ON refund');
            $this->db->executeStatement('DROP FUNCTION IF EXISTS '.$probe.'()');
        }

        self::assertSame(1, $exitCode, $output);
        self::assertSame(0, $this->refundCount($paymentId), 'Первый возврат откатан');
        self::assertSame($before, $this->paymentSnapshot($paymentId), 'Списание и учёт откатаны');
        self::assertSame(['expired', 'expired'], array_column($this->seatRows(), 'status'));
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->jobCount());
        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('failed', $accepted['processing_status']);
        self::assertMatchesRegularExpression(
            '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/',
            (string) $accepted['last_error'],
        );
    }

    #[TestDox('Противоречивый снимок сроков диагностируется без частичного решения')]
    public function testContradictoryHoldSnapshotIsDiagnosedWithoutPartialDecision(): void
    {
        $paymentHold = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->seedSeats($this->eventId, $this->groupId, [
            ['name' => 'Анна', 'status' => 'pending_payment', 'holdExpiresAt' => new \DateTimeImmutable('+10 minutes')],
            ['name' => 'Борис', 'status' => 'expired', 'holdExpiresAt' => $paymentHold],
        ]);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $paymentHold);
        $before = $this->seatRows();

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame($before, $this->seatRows(), 'Ни одно место не подтверждено и не возвращено частично');
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->refundCount($paymentId));
        self::assertSame(0, $this->jobCount());
        $payment = $this->paymentSnapshot($paymentId);
        self::assertNull($payment['accounted_at']);
        self::assertSame('open', $payment['review_status']);
        self::assertSame('hold_snapshot_conflict', $payment['review_reason']);
        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('processed', $accepted['processing_status']);
        self::assertSame('hold_snapshot_conflict', $accepted['result']);
    }

    #[TestDox('Просроченный pending восстанавливается, освобождая частичный индекс email')]
    public function testStalePendingSeatIsRestoredAndBlocksNoEmailIndex(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->seedSeats($this->eventId, $this->groupId, [
            ['name' => 'Анна', 'status' => 'pending_payment', 'holdExpiresAt' => $holdExpiresAt],
            ['name' => 'Борис', 'status' => 'expired', 'holdExpiresAt' => $holdExpiresAt],
        ]);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $before = $this->seatRows();

        $otherAuthorId = $this->seedUser('late-other-'.$this->eventId.'@example.org');
        $this->userIds[] = $otherAuthorId;
        $otherGroupId = $this->seedGroup($this->eventId, $otherAuthorId);
        $borisEmail = (string) $this->db->fetchOne('SELECT normalized_email FROM registration WHERE id = ?', [$seatIds[1]]);
        // Просроченная бронь с тем же email всё ещё занимает частичный индекс.
        $freedSeat = $this->seedSeats($this->eventId, $otherGroupId, [
            ['name' => 'Другой', 'status' => 'pending_payment', 'holdExpiresAt' => $holdExpiresAt, 'email' => $borisEmail],
        ], $otherAuthorId);
        $activeSeat = $this->seedSeats($this->eventId, $otherGroupId, [
            ['name' => 'Активный', 'status' => 'confirmed', 'holdExpiresAt' => new \DateTimeImmutable('+10 minutes'), 'email' => 'active-'.$this->eventId.'@example.org'],
        ], $otherAuthorId);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $after = array_column($this->seatRows(), 'status', 'id');
        self::assertSame('confirmed', $after[$seatIds[0]]);
        self::assertSame('confirmed', $after[$seatIds[1]]);
        self::assertSame(array_column($before, 'hold_expires_at'), array_column($this->seatRows(), 'hold_expires_at'), 'Исходный срок не продлён');
        self::assertSame(array_column($before, 'hold_created_at'), array_column($this->seatRows(), 'hold_created_at'));
        self::assertSame('expired', (string) $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$freedSeat[0]]));
        self::assertSame('confirmed', (string) $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$activeSeat[0]]), 'Активный участник не вытеснен');
        $transitions = array_map(static fn (array $row): string => $row['from'].'->'.$row['to'], $this->historyFor($seatIds[0]));
        sort($transitions);
        self::assertSame(['expired->confirmed', 'pending_payment->expired'], $transitions);
        self::assertSame([['from' => 'expired', 'to' => 'confirmed']], $this->historyFor($seatIds[1]));
        self::assertSame('restored_2_seats', $this->acceptedRow($notificationId)['result']);
        self::assertCount(2, $this->confirmedJobs());
        self::assertSame(1, $this->summaryJobCount());
    }

    #[TestDox('Сохранённое уведомление с ожиданием 2.1 обрабатывается, а deferral чужой задачи остаётся ждать')]
    public function testStoredLegacyDeferralIsProcessedAfterDelivery(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);

        // Строки старой поставки: 2.1 воркер подхватывает, ожидание 3.1 — нет.
        $legacyId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->db->executeStatement(
            "UPDATE payment_webhook SET result = 'deferred:late_capture_requires_task_2_1', processed_at = NULL WHERE gateway_event_id = ?",
            [$legacyId],
        );
        $foreignId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->db->executeStatement(
            "UPDATE payment_webhook SET result = 'deferred:composition_changed_requires_task_3_1', processed_at = NULL WHERE gateway_event_id = ?",
            [$foreignId],
        );

        [$exitCode, $output] = $this->runApply();

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('applied 1', $output);
        self::assertSame('processed', $this->acceptedRow($legacyId)['processing_status']);
        self::assertSame('restored_2_seats', $this->acceptedRow($legacyId)['result']);
        self::assertSame(['confirmed', 'confirmed'], array_column($this->seatRows(), 'status'));
        $foreign = $this->acceptedRow($foreignId);
        self::assertSame('received', $foreign['processing_status']);
        self::assertSame('deferred:composition_changed_requires_task_3_1', $foreign['result']);
        self::assertNull($foreign['processed_at']);
        self::assertNotNull($this->paymentSnapshot($paymentId)['accounted_at']);

        [$secondExit, $secondOutput] = $this->runApply();
        self::assertSame(0, $secondExit);
        self::assertStringContainsString('applied 0', $secondOutput, 'Очередь не голодает на чужом deferral');
        self::assertSame('deferred:composition_changed_requires_task_3_1', $this->acceptedRow($foreignId)['result']);
    }

    #[TestDox('Действующая бронь снятого с публикации мероприятия подтверждается без нового срока')]
    public function testActiveHoldOnUnpublishedEventIsConfirmedWithoutNewHold(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable('+10 minutes'));
        $capturedAt = (new \DateTimeImmutable())->modify('-2 minutes');

        $this->scenario(['published' => false, 'startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->heldSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $before = $this->seatRows();

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $after = $this->seatRows();
        self::assertSame(['confirmed', 'confirmed'], array_column($after, 'status'));
        self::assertSame(array_column($before, 'hold_expires_at'), array_column($after, 'hold_expires_at'), 'Срок не продлён');
        self::assertSame(['pending_payment', 'pending_payment'], array_column($before, 'status'));
        self::assertSame('confirmed_2_seats', $this->acceptedRow($notificationId)['result']);
        self::assertSame(0, $this->refundCount($paymentId));
    }

    #[TestDox('Два воркера одновременно применяют одно позднее списание ровно один раз')]
    public function testConcurrentWorkersApplyOneLateCaptureOnce(): void
    {
        $holdExpiresAt = (new \DateTimeImmutable())->modify('-10 minutes');
        $capturedAt = (new \DateTimeImmutable())->modify('-5 minutes');

        $this->scenario(['capacity' => 1, 'startsAt' => new \DateTimeImmutable('+30 days')]);
        $seatIds = $this->releasedSeats(['Анна', 'Борис'], $holdExpiresAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, $holdExpiresAt);
        $this->seedCompetingSeats(1, false, 0, $seatIds);
        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);

        $inputs = [];
        $processes = [];
        $this->db->beginTransaction();
        $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$this->eventId]);
        try {
            foreach ([1, 2] as $index) {
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/payment-apply-race.php'],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'PAYMENT_RACE_NAME' => 'payment-apply-race-'.$index],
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
            $until = microtime(true) + 10;
            $waiting = 0;
            do {
                foreach ($processes as $process) {
                    $process->isRunning();
                }
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne(
                    "SELECT count(*) FROM pg_stat_activity
                     WHERE application_name IN ('payment-apply-race-1', 'payment-apply-race-2') AND wait_event_type = 'Lock'",
                );
                if (2 === $waiting) {
                    break;
                }
                usleep(20000);
            } while (microtime(true) < $until);
            self::assertSame(2, $waiting, 'Оба воркера действительно ждут блокировку мероприятия: '.implode(' | ', array_map(
                static fn (Process $process): string => $process->getOutput().' '.$process->getErrorOutput(),
                $processes,
            )));
            $this->db->commit();

            $outputs = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $outputs[] = $process->getOutput();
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

        $applied = array_filter($outputs, static fn (string $output): bool => str_contains($output, 'applied 1'));
        self::assertCount(1, $applied, 'Ровно один воркер применил решение: '.json_encode($outputs));
        self::assertNotNull($this->paymentSnapshot($paymentId)['accounted_at']);
        self::assertSame(2, $this->refundCount($paymentId), 'Возвраты назначены один раз');
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->jobCount());
        self::assertSame('processed', $this->acceptedRow($notificationId)['processing_status']);
        self::assertSame('refund_reserved_2_seats', $this->acceptedRow($notificationId)['result']);
    }

    /** @param array{capacity?: int, published?: bool, startsAt?: \DateTimeImmutable} $event */
    private function scenario(array $event = []): void
    {
        $this->eventId = 'late-'.bin2hex(random_bytes(5));
        $this->eventIds[] = $this->eventId;
        $this->seedEvent($this->eventId, [
            'capacity' => $event['capacity'] ?? 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            'startsAt' => ($event['startsAt'] ?? new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:sP'),
            'published' => $event['published'] ?? true,
        ]);
        $this->authorId = $this->seedUser('late-author-'.$this->eventId.'@example.org');
        $this->userIds[] = $this->authorId;
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
    }

    /** @return list<string> */
    private function releasedSeats(array $names, \DateTimeImmutable $holdExpiresAt): array
    {
        return $this->seedSeats($this->eventId, $this->groupId, array_map(
            static fn (string $name): array => ['name' => $name, 'status' => 'expired', 'holdExpiresAt' => $holdExpiresAt],
            $names,
        ));
    }

    /** @return list<string> */
    private function heldSeats(array $names, \DateTimeImmutable $holdExpiresAt): array
    {
        return $this->seedSeats($this->eventId, $this->groupId, array_map(
            static fn (string $name): array => ['name' => $name, 'status' => 'pending_payment', 'holdExpiresAt' => $holdExpiresAt],
            $names,
        ));
    }

    /** @return list<string> */
    private function seedSeats(string $eventId, string $groupId, array $seats, ?string $authorId = null): array
    {
        $ids = [];
        foreach ($seats as $index => $seat) {
            $id = $this->uuid();
            $email = $seat['email'] ?? 'late-seat-'.$index.'-'.$eventId.'@example.org';
            $this->db->executeStatement(
                'INSERT INTO registration (id, event_id, group_id, created_by, normalized_email, participant_email_snapshot,
                     participant_name_snapshot, status, price_amount_minor, price_currency, hold_created_at, hold_expires_at,
                     confirmed_at, cancelled_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?)',
                [
                    $id,
                    $eventId,
                    $groupId,
                    $authorId ?? $this->authorId,
                    strtolower(trim($email)),
                    $email,
                    $seat['name'],
                    $seat['status'],
                    self::SEAT_PRICE,
                    'RUB',
                    $seat['holdExpiresAt']->modify('-15 minutes')->format('Y-m-d H:i:sP'),
                    $seat['holdExpiresAt']->format('Y-m-d H:i:sP'),
                    'confirmed' === $seat['status'] ? $seat['holdExpiresAt']->format('Y-m-d H:i:sP') : null,
                    (new \DateTimeImmutable('-20 minutes'))->modify('+'.$index.' seconds')->format('Y-m-d H:i:sP'),
                    (new \DateTimeImmutable('-20 minutes'))->modify('+'.$index.' seconds')->format('Y-m-d H:i:sP'),
                ],
            );
            $ids[] = $id;
        }

        return $ids;
    }

    /** @return array{string, string} */
    private function seedAttempt(array $seatIds, \DateTimeImmutable $holdExpiresAt, int $paymentVersion = 1): array
    {
        $paymentId = $this->uuid();
        $gatewayPaymentId = 'gw-late-'.$this->eventId.'-'.bin2hex(random_bytes(4));
        $amountMinor = self::SEAT_PRICE * count($seatIds);
        $requestBody = json_encode([
            'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $this->groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => (string) $paymentVersion,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->executeStatement(
            "INSERT INTO payment (id, group_id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                                  idempotency_key, request_body, created_at, updated_at, status, offered, review_status,
                                  gateway_payment_id, redirect_url)
             VALUES (?, ?, ?, 1, ?, ?, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), 'pending', true,
                     'not_required', ?, ?)",
            [
                $paymentId,
                $this->groupId,
                $paymentVersion,
                $holdExpiresAt->format('Y-m-d H:i:sP'),
                $amountMinor,
                'eh-late-'.bin2hex(random_bytes(8)),
                $requestBody,
                $gatewayPaymentId,
                'http://gateway.test/pay/'.$gatewayPaymentId,
            ],
        );
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement(
                'INSERT INTO payment_breakdown (id, price_amount_minor, payment_id, registration_id) VALUES (gen_random_uuid(), ?, ?, ?)',
                [self::SEAT_PRICE, $paymentId, $seatId],
            );
        }

        return [$paymentId, $gatewayPaymentId];
    }

    /** @param list<string> $ownSeatIds */
    private function seedCompetingSeats(int $outsiders, bool $sameEmail, int $representativeSeats, array $ownSeatIds): void
    {
        for ($index = 0; $index < $outsiders; ++$index) {
            $this->seedSeats($this->eventId, $this->seedGroup($this->eventId, $this->authorId), [[
                'name' => 'Другой участник '.$index,
                'status' => 'confirmed',
                'holdExpiresAt' => new \DateTimeImmutable('+10 minutes'),
                'email' => 'outsider-'.$index.'-'.$this->eventId.'@example.org',
            ]]);
        }
        if ($sameEmail) {
            $email = (string) $this->db->fetchOne('SELECT normalized_email FROM registration WHERE id = ?', [$ownSeatIds[0]]);
            $this->seedSeats($this->eventId, $this->seedGroup($this->eventId, $this->authorId), [[
                'name' => 'Занявший email',
                'status' => 'confirmed',
                'holdExpiresAt' => new \DateTimeImmutable('+10 minutes'),
                'email' => $email,
            ]]);
        }
        if ($representativeSeats > 0) {
            $otherAuthorGroup = $this->seedGroup($this->eventId, $this->authorId);
            for ($index = 0; $index < $representativeSeats; ++$index) {
                $this->seedSeats($this->eventId, $otherAuthorGroup, [[
                    'name' => 'Участник автора '.$index,
                    'status' => 'confirmed',
                    'holdExpiresAt' => new \DateTimeImmutable('+10 minutes'),
                    'email' => 'author-seat-'.$index.'-'.$this->eventId.'@example.org',
                ]]);
            }
        }
    }

    private function cancelSeat(string $seatId, \DateTimeImmutable $cancelledAt): void
    {
        $this->db->executeStatement(
            "UPDATE registration SET status = 'cancelled', cancelled_at = ?, hold_created_at = NULL, hold_expires_at = NULL WHERE id = ?",
            [$cancelledAt->format('Y-m-d H:i:s.uP'), $seatId],
        );
        // Снимок отмены: команда отмены сохраняет его атомарно с освобождением места.
        $this->db->executeStatement(
            'INSERT INTO registration_cancellation (cancellation_id, registration_id, actor_id, cancelled_at,
                 starts_at_at_cancellation, event_source_version, refund_window)
             VALUES (gen_random_uuid(), ?, ?, ?, (SELECT starts_at FROM event_content WHERE source_id = ?), 1, ?)',
            [
                $seatId,
                $this->authorId,
                $cancelledAt->format('Y-m-d H:i:s.uP'),
                $this->eventId,
                CancellationRefundWindow::between(
                    $cancelledAt,
                    new \DateTimeImmutable((string) $this->db->fetchOne('SELECT starts_at::text FROM event_content WHERE source_id = ?', [$this->eventId])),
                )->value,
            ],
        );
        $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$this->groupId]);
    }

    private function deliverSuccess(
        string $paymentId,
        string $gatewayPaymentId,
        \DateTimeImmutable $capturedAt,
        int $paymentVersion = 1,
    ): string {
        $amountMinor = (int) $this->db->fetchOne('SELECT amount_minor::text FROM payment WHERE id = ?', [$paymentId]);
        $body = json_encode([
            'id' => 'wh-'.$this->eventId.'-'.bin2hex(random_bytes(4)),
            'type' => 'notification',
            'event' => 'payment.succeeded',
            'created_at' => '2026-11-30T09:10:00.000Z',
            'object' => [
                'id' => $gatewayPaymentId,
                'status' => 'succeeded',
                'paid' => true,
                'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
                'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                'description' => 'Оплата заявки — Митап',
                'metadata' => [
                    'order_id' => $this->groupId,
                    'payment_attempt_id' => $paymentId,
                    'payment_version' => (string) $paymentVersion,
                ],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
                'created_at' => '2026-11-30T09:00:00.123Z',
                'expires_at' => '2026-11-30T10:00:00.123Z',
                'captured_at' => $this->instant($capturedAt),
                'test' => true,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $this->deliver($body);
    }

    /** @return array{int, string} */
    private function runApply(): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::APPLY_COMMAND), 'Команда воркера зарегистрирована');
        $tester = new CommandTester($application->find(self::APPLY_COMMAND));
        $exitCode = $tester->execute(['--once' => true, '--limit' => 10]);

        return [$exitCode, $tester->getDisplay()];
    }

    private function deliver(string $body): string
    {
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => (string) $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $this->gatewaySecret()),
        ], $body);
        $response = $this->client->getResponse();
        self::assertSame(202, $response->getStatusCode(), (string) $response->getContent());

        return (string) $document['id'];
    }

    private function seatRows(): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status, price_amount_minor::text AS price_amount_minor,
                    hold_created_at::text AS hold_created_at, hold_expires_at::text AS hold_expires_at,
                    confirmed_at::text AS confirmed_at, cancelled_at::text AS cancelled_at
             FROM registration WHERE group_id = ? ORDER BY created_at, id',
            [$this->groupId],
        );
    }

    private function paymentSnapshot(string $paymentId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT status, offered, amount_minor::text AS amount_minor,
                    to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS captured_at,
                    accounted_at::text AS accounted_at, review_status, review_reason
             FROM payment WHERE id = ?",
            [$paymentId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function history(): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT h.from_status, h.to_status FROM registration_history h
             JOIN registration r ON r.id = h.registration_id
             WHERE r.group_id = ? ORDER BY h.occurred_at, h.registration_id',
            [$this->groupId],
        );

        return array_map(static fn (array $row): array => ['from' => (string) $row['from_status'], 'to' => (string) $row['to_status']], $rows);
    }

    /** @return list<array{from: string, to: string}> */
    private function historyFor(string $seatId): array
    {
        return array_map(static fn (array $row): array => ['from' => (string) $row['from_status'], 'to' => (string) $row['to_status']], $this->db->fetchAllAssociative(
            'SELECT from_status, to_status FROM registration_history WHERE registration_id = ? ORDER BY occurred_at, id',
            [$seatId],
        ));
    }

    private function confirmedJobs(): array
    {
        return $this->db->fetchFirstColumn(
            "SELECT deduplication_key FROM email_delivery
             WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
             ORDER BY deduplication_key",
            [$this->eventId],
        );
    }

    private function summaryJobCount(): int
    {
        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM email_delivery WHERE deduplication_key LIKE 'registration-group:%:summary'
               AND deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
            [$this->eventId],
        );
    }

    private function sortedSummaryNames(): array
    {
        $payload = $this->db->fetchOne(
            "SELECT payload::text FROM email_delivery WHERE deduplication_key = ?",
            ['registration-group:'.$this->groupId.':summary'],
        );
        self::assertIsString($payload);
        $document = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $names = array_map('strval', (array) $document['participant_names']);
        sort($names);

        return $names;
    }

    private function jobCount(): int
    {
        return count($this->jobs());
    }

    private function jobs(): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT deduplication_key, recipient_email, template, payload::text AS payload, status
             FROM email_delivery
             WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)
             ORDER BY deduplication_key",
            [$this->eventId, $this->eventId],
        );
    }

    private function refundCount(string $paymentId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM refund WHERE payment_id = ?', [$paymentId]);
    }

    private function refunds(string $paymentId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT reason, scope, amount_minor::text AS amount_minor, registration_id::text AS registration_id,
                    share_key, status
             FROM refund WHERE payment_id = ? ORDER BY share_key',
            [$paymentId],
        );
    }

    /** @param list<array<string, mixed>> $before */
    private function assertRestored(array $before, string $notificationId, string $expected): void
    {
        self::assertSame(['confirmed', 'confirmed'], array_column($this->seatRows(), 'status'));
        self::assertSame(array_column($before, 'hold_expires_at'), array_column($this->seatRows(), 'hold_expires_at'));
        self::assertCount(2, $this->history());
        self::assertCount(2, $this->confirmedJobs());
        self::assertSame(1, $this->summaryJobCount());
        self::assertSame('confirmed' === $expected ? 'confirmed_2_seats' : 'restored_2_seats', $this->acceptedRow($notificationId)['result']);
        $paymentId = (string) $this->db->fetchOne(
            'SELECT id::text FROM payment WHERE group_id = ? ORDER BY created_at LIMIT 1',
            [$this->groupId],
        );
        self::assertSame(0, $this->refundCount($paymentId));
    }

    /**
     * @param list<string> $seatIds
     * @param list<array<string, mixed>> $before
     */
    private function assertSeatRefunds(string $paymentId, array $seatIds, array $before, string $notificationId): void
    {
        self::assertSame(['expired', 'expired'], array_column($this->seatRows(), 'status'), 'Позднее списание места не возвращает');
        self::assertSame(array_column($before, 'hold_expires_at'), array_column($this->seatRows(), 'hold_expires_at'));
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->jobCount());
        self::assertSame('refund_reserved_2_seats_after_start', $this->acceptedRow($notificationId)['result']);
        $this->assertRefunds($paymentId, $seatIds, 'late_capture_unrestored');
    }

    /** @param list<array<string, mixed>> $before */
    private function assertWholePaymentRefund(string $paymentId, array $before, string $notificationId): void
    {
        self::assertSame(array_column($before, 'status'), array_column($this->seatRows(), 'status'), 'Места не меняются при полном возврате');
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->jobCount());
        self::assertSame('refund_reserved_capture_after_start', $this->acceptedRow($notificationId)['result']);
        $refunds = $this->refunds($paymentId);
        self::assertCount(1, $refunds);
        self::assertSame('capture_after_start', $refunds[0]['reason']);
        self::assertSame('payment', $refunds[0]['scope']);
        self::assertSame((string) $this->paymentSnapshot($paymentId)['amount_minor'], $refunds[0]['amount_minor']);
    }

    /** @param list<string> $seatIds */
    private function assertRefunds(string $paymentId, array $seatIds, string $reason): void
    {
        $refunds = $this->refunds($paymentId);
        self::assertCount(count($seatIds), $refunds, 'Возврат назначен за каждую невосстановленную долю');
        self::assertSame(array_fill(0, count($seatIds), $reason), array_column($refunds, 'reason'));
        self::assertSame(array_fill(0, count($seatIds), 'seat'), array_column($refunds, 'scope'));
        self::assertSame(array_fill(0, count($seatIds), (string) self::SEAT_PRICE), array_column($refunds, 'amount_minor'));
        $registrationIds = array_map('strval', array_column($refunds, 'registration_id'));
        sort($registrationIds);
        $expectedSeats = $seatIds;
        sort($expectedSeats);
        self::assertSame($expectedSeats, $registrationIds);
        self::assertSame(array_fill(0, count($seatIds), 'reserved'), array_column($refunds, 'status'));
    }

    /** @return array<string, mixed> */
    private function acceptedRow(string $notificationId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT processing_status, result, last_error, processed_at::text AS processed_at, payment_id::text AS payment_id
             FROM payment_webhook WHERE gateway_event_id = ?",
            [$notificationId],
        );
        self::assertIsArray($row, 'Уведомление '.$notificationId.' не сохранено');

        return $row;
    }

    private function instant(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function expectedUtc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function money(int $amountMinor): string
    {
        return intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
    }

    private function gatewaySecret(): string
    {
        $secret = $_ENV['PAYMENT_GATEWAY_SECRET'] ?? $_SERVER['PAYMENT_GATEWAY_SECRET'] ?? getenv('PAYMENT_GATEWAY_SECRET');

        return is_string($secret) && '' !== $secret ? $secret : self::DEFAULT_GATEWAY_SECRET;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

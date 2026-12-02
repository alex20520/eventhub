<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Identity\Participant;
use App\Payment\ChangeGroupPaymentComposition;
use App\Payment\Entity\Payment;
use App\Payment\PlanCancellationPayment;
use App\Payment\RecoverRefunds;
use App\Payment\RefundRecoveryOutcome;
use App\Payment\Repository\PaymentRepository;
use App\Payment\Repository\RefundRepository;
use App\Payment\ReserveRefundIntent;
use App\Registration\CancelRegistration;
use App\Registration\CancellationRefundWindow;
use App\Registration\RegistrationAccess;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Возврат по отмене в долях учитываемого платежа')]
final class PaymentCancellationIntegrationTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string APPLY = 'app:payment:apply';
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';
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
            $this->db->executeStatement(
                "DELETE FROM email_delivery WHERE deduplication_key IN (
                    SELECT 'refund:' || f.id || ':completed' FROM refund f
                    JOIN payment p ON p.id = f.payment_id WHERE p.group_id IN (".$groups.'))',
                [$eventId],
            );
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

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function windowCases(): iterable
    {
        // [момент отмены относительно начала, момент списания относительно начала, положен возврат]
        yield 'списание до отмены, больше двадцати четырёх часов до начала' => ['-25 hours', '-26 hours', true];
        yield 'списание до отмены, ровно двадцать четыре часа до начала' => ['-24 hours', '-25 hours', true];
        yield 'списание до отмены, меньше двадцати четырёх часов до начала' => ['-23 hours', '-24 hours', false];
        yield 'списание и отмена совпадают ровно за двадцать четыре часа' => ['-24 hours', '-24 hours', true];
        yield 'списание и отмена совпадают меньше чем за двадцать четыре часа' => ['-23 hours', '-23 hours', false];
    }

    #[DataProvider('windowCases')]
    #[TestDox('Списание не позднее отмены возвращает сохранённую долю по правилу 24 часов')]
    public function testCaptureAtOrBeforeCancellationFollowsTheSavedStart(
        string $cancelledOffset,
        string $capturedOffset,
        bool $refundExpected,
    ): void {
        $startsAt = $this->base()->modify('+48 hours');
        $cancelledAt = $startsAt->modify($cancelledOffset);
        $capturedAt = $startsAt->modify($capturedOffset);

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $before = $this->seatRows();
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $this->assertCancelledSeatStaysCancelled($seatIds[0], $seatIds[1], $before);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $this->assertCancelledShareRefund($paymentId, $seatIds[0], $refundExpected);

        // Основание решения — начало, сохранённое при отмене, а не текущее событие.
        self::assertSame(
            $cancelledAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            (string) $this->db->fetchOne(
                "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM registration_cancellation WHERE registration_id = ?",
                [$seatIds[0]],
            ),
            'Снимок отмены сохранён нетронутым обработкой платежа',
        );
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function paymentRaceCases(): iterable
    {
        yield from self::windowCases();
        yield 'списание после отмены внутри 24 часов' => ['-23 hours', '-22 hours', true];
    }

    #[DataProvider('paymentRaceCases')]
    #[TestDox('Одинаковые факты дают тот же возврат при обоих порядках команды отмены и webhook')]
    public function testCancellationAndWebhookOrderHaveTheSameFinancialResult(
        string $cancelledOffset,
        string $capturedOffset,
        bool $refundExpected,
    ): void {
        // Доставка всегда позже обоих фактов и внутри 24 часов до начала.
        $startsAt = $this->base()->setTimezone(new \DateTimeZone('UTC'))->modify('+21 hours');
        $cancelledAt = $startsAt->modify($cancelledOffset);
        $capturedAt = $startsAt->modify($capturedOffset);
        $outcomes = [];

        foreach (['webhook_first', 'cancellation_first'] as $order) {
            $this->scenario($startsAt);
            $seatIds = $this->heldSeats(['Анна', 'Борис']);
            $before = $this->seatRows();
            [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

            if ('webhook_first' === $order) {
                $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
                [$exitCode, $output] = $this->runApply();
                self::assertSame(0, $exitCode, $output);
            }

            $this->cancelAt($seatIds[0], $cancelledAt);
            $snapshot = $this->cancellationSnapshot($seatIds[0]);
            self::assertSame($startsAt->format('Y-m-d\TH:i:s.u\Z'), $snapshot['starts_at_at_cancellation']);
            self::assertSame($cancelledAt->format('Y-m-d\TH:i:s.u\Z'), $snapshot['cancelled_at']);

            // Актуальная дата дала бы противоположное решение для списания
            // до отмены или одновременно с ней; обработчик обязан читать снимок.
            $currentStartsAt = $cancelledAt->modify($refundExpected ? '+12 hours' : '+48 hours');
            $this->db->executeStatement('UPDATE event_content SET starts_at = ? WHERE source_id = ?', [
                $this->exact($currentStartsAt), $this->eventId,
            ]);
            if ('cancellation_first' === $order) {
                self::assertSame([], $this->refunds($paymentId), 'Без подтверждённого списания возврат ещё не назначен');
                $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
                [$exitCode, $output] = $this->runApply();
                self::assertSame(0, $exitCode, $output);
            }

            $receivedAt = new \DateTimeImmutable((string) $this->db->fetchOne(
                'SELECT received_at FROM payment_webhook WHERE gateway_event_id = ?', [$notificationId],
            ));
            self::assertGreaterThan($cancelledAt, $receivedAt, 'Доставка не подменяет фактическое время списания');
            self::assertGreaterThan($capturedAt, $receivedAt);
            self::assertSame(CancellationRefundWindow::LessThan24Hours, CancellationRefundWindow::between($receivedAt, $startsAt));
            self::assertSame($snapshot, $this->cancellationSnapshot($seatIds[0]), 'Применение webhook не меняет снимок');
            $statuses = array_column($this->seatRows(), 'status', 'id');
            self::assertSame('cancelled', $statuses[$seatIds[0]], $order);
            self::assertSame('confirmed', $statuses[$seatIds[1]], $order);
            self::assertSame(
                array_column($before, 'hold_expires_at', 'id')[$seatIds[1]],
                array_column($this->seatRows(), 'hold_expires_at', 'id')[$seatIds[1]],
            );
            self::assertSame(1, (int) $this->db->fetchOne(
                "SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$seatIds[0]],
            ));
            $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
            $this->assertCancelledShareRefund($paymentId, $seatIds[0], $refundExpected);
            $outcomes[] = [
                'snapshot' => $snapshot,
                'statuses' => [$statuses[$seatIds[0]], $statuses[$seatIds[1]]],
                'refunds' => array_map(static fn (array $refund): array => array_intersect_key(
                    $refund, array_flip(['reason', 'scope', 'amount_minor', 'status']),
                ), $this->refunds($paymentId)),
            ];
        }

        self::assertSame($outcomes[0], $outcomes[1], 'Финансовое решение определяется фактами, а не порядком обработки');
    }

    /**
     * @return iterable<string, array{string, string, int, bool}>
     */
    public static function microsecondCases(): iterable
    {
        // [момент отмены, момент списания (от текущей секунды), часы до начала, положен возврат]
        yield 'списание .250 до отмены .750 внутри одной секунды' => ['+2 hours +750 milliseconds', '+2 hours +250 milliseconds', 25, false];
        yield 'отмена .250 до списания .750 внутри одной секунды' => ['+2 hours +250 milliseconds', '+2 hours +750 milliseconds', 25, true];
        yield 'равные моменты с дробью меньше чем за двадцать четыре часа' => ['+2 hours +750 milliseconds', '+2 hours +750 milliseconds', 25, false];
        yield 'равные моменты с дробью больше чем за двадцать четыре часа' => ['+1 hour -250 milliseconds', '+1 hour -250 milliseconds', 25, true];
        yield 'равные моменты ровно за двадцать четыре часа' => ['+1 hour', '+1 hour', 25, true];
        yield 'микросекунда до границы двадцати четырёх часов' => ['+1 hour -1 microsecond', '+59 minutes +250 milliseconds', 25, true];
        yield 'микросекунда после границы двадцати четырёх часов' => ['+1 hour +1 microsecond', '+1 hour', 25, false];
    }

    #[DataProvider('microsecondCases')]
    #[TestDox('Порядок фактов внутри одной секунды решают точные моменты, а не усечение')]
    public function testMicrosecondOrderDecidesWithoutTruncation(
        string $cancelledOffset,
        string $capturedOffset,
        int $startsOffsetHours,
        bool $refundExpected,
    ): void {
        $base = $this->base();
        $startsAt = $base->modify(sprintf('+%d hours', $startsOffsetHours));
        $cancelledAt = $base->modify($cancelledOffset);
        $capturedAt = $base->modify($capturedOffset);

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $before = $this->seatRows();
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess(
            $paymentId, $gatewayPaymentId,
            $capturedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
        );
        $this->runApply();

        $this->assertCancelledSeatStaysCancelled($seatIds[0], $seatIds[1], $before);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $this->assertCancelledShareRefund($paymentId, $seatIds[0], $refundExpected);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $manager->clear();
        $payment = $manager->find(Payment::class, $paymentId);
        self::assertInstanceOf(Payment::class, $payment);
        self::assertInstanceOf(\DateTimeImmutable::class, $payment->getCapturedAt());
        self::assertSame(
            $this->exact($capturedAt), $this->exact($payment->getCapturedAt()),
            'Миллисекунды подписанного webhook перечитываются через ORM с дополнением нулями.',
        );
    }

    #[TestDox('Списание после отмены возвращает долю полностью независимо от правила 24 часов')]
    public function testCaptureAfterCancellationRefundsTheShareRegardlessOfTheWindow(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $cancelledAt = $startsAt->modify('-2 hours');
        $capturedAt = $startsAt->modify('-1 hour');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $before = $this->seatRows();
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        $this->assertCancelledSeatStaysCancelled($seatIds[0], $seatIds[1], $before);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $this->assertCancelledShareRefund($paymentId, $seatIds[0], true);
        self::assertSame(
            'confirmed_1_seats_and_1_cancelled_shares',
            $this->acceptedRow($notificationId)['result'],
            'Учитываемый платёж подтверждает оставшееся место и возвращает долю отменённого',
        );

        // Повтор под новым event.id не должен дать вторых денег, истории или писем.
        $paymentBefore = $this->paymentSnapshot($paymentId);
        $refundsBefore = $this->refunds($paymentId);
        $historyBefore = $this->history();
        $jobsBefore = [$this->confirmedJobs(), $this->summaryJobCount()];

        $repeatId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        self::assertNotSame($notificationId, $repeatId, 'Повтор приходит под новым event.id');
        $this->runApply();

        self::assertSame('already_accounted', $this->acceptedRow($repeatId)['result']);
        self::assertSame($paymentBefore, $this->paymentSnapshot($paymentId), 'Учтённое списание и accounted_at не переписаны');
        self::assertSame($refundsBefore, $this->refunds($paymentId), 'Вторых возвратов нет');
        self::assertSame($historyBefore, $this->history(), 'Второй истории нет');
        self::assertSame($jobsBefore, [$this->confirmedJobs(), $this->summaryJobCount()], 'Вторых писем нет');
        self::assertSame([$paymentId], $this->accountedPaymentIds());
    }

    #[TestDox('Возврат решает начало, сохранённое при отмене, а не актуальное начало события')]
    public function testSavedStartDecidesWhenTheCurrentStartWouldDenyTheRefund(): void
    {
        $base = $this->base();
        $startsAtAtCancellation = $base->modify('+48 hours');
        $cancelledAt = $base->modify('+23 hours');
        $capturedAt = $base->modify('+22 hours');
        $currentStartsAt = $base->modify('+30 hours');

        $this->scenario($startsAtAtCancellation);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $cancelledAt, $startsAtAtCancellation);
        $snapshotBefore = $this->cancellationSnapshot($seatIds[0]);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));
        // Перенос начала после отмены: по актуальной дате возврат был бы не положен.
        $this->db->executeStatement('UPDATE event_content SET starts_at = ? WHERE source_id = ?', [
            $currentStartsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
            $this->eventId,
        ]);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(
            CancellationRefundWindow::LessThan24Hours,
            CancellationRefundWindow::between($cancelledAt, $currentStartsAt),
            'По актуальному началу возврат не положен',
        );
        self::assertSame(CancellationRefundWindow::AtOrBefore24Hours->value, $snapshotBefore['refund_window']);
        self::assertLessThan($currentStartsAt, $capturedAt, 'Списание остаётся до актуального начала');
        self::assertCancelledShareRefund($paymentId, $seatIds[0], true);
        self::assertSame($snapshotBefore, $this->cancellationSnapshot($seatIds[0]), 'Снимок отмены не переписан');
        self::assertSame('cancelled', array_column($this->seatRows(), 'status', 'id')[$seatIds[0]]);
        self::assertSame('confirmed', array_column($this->seatRows(), 'status', 'id')[$seatIds[1]]);
        self::assertSame('confirmed_1_seats_and_1_cancelled_shares', $this->acceptedRow($notificationId)['result']);
    }

    #[TestDox('Оплата прежней суммы до отмены всех мест возвращает весь отменённый состав')]
    public function testCaptureBeforeCancellingEverySeatRefundsTheWholeOldAmount(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $capturedAt = $startsAt->modify('-26 hours');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        // Первое место отменено за 24 часа до начала, второе — уже после списания.
        $this->cancelSeat($seatIds[0], $startsAt->modify('-25 hours'), $startsAt);
        $this->cancelSeat($seatIds[1], $capturedAt->modify('+30 minutes'), $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(['cancelled', 'cancelled'], array_column($this->seatRows(), 'status'), 'Отменённые места не восстанавливаются');
        self::assertCount(0, $this->history(), 'Ни одно место не подтверждено');
        self::assertSame(0, $this->jobCount(), 'Подтверждений отменённым местам нет');
        self::assertSame('no_seats_confirmed_and_2_cancelled_shares', $this->acceptedRow($notificationId)['result']);

        $refunds = $this->refunds($paymentId);
        self::assertCount(2, $refunds, 'Возвращена доля каждого отменённого места');
        self::assertSame(['cancelled_share', 'cancelled_share'], array_column($refunds, 'reason'));
        $refunded = array_sum(array_map('intval', array_column($refunds, 'amount_minor')));
        self::assertSame($this->paymentAmountMinor($paymentId), $refunded, 'Возвращена вся списанная сумма без остатка');
        self::assertSame(2 * self::SEAT_PRICE, $refunded);
    }

    #[TestDox('Списание после отмены всех мест внутри 24 часов возвращает обе доли')]
    public function testCaptureAfterEveryCancellationRefundsAllCancelledShares(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $capturedAt = $startsAt->modify('-20 hours');
        $firstCancelledAt = $startsAt->modify('-21 hours');
        $secondCancelledAt = $startsAt->modify('-20 hours -30 minutes');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $firstCancelledAt, $startsAt);
        $this->cancelSeat($seatIds[1], $secondCancelledAt, $startsAt);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        $this->runApply();

        self::assertSame(
            CancellationRefundWindow::LessThan24Hours,
            CancellationRefundWindow::between($secondCancelledAt, $startsAt),
            'Правило 24 часов само по себе возврата не даёт',
        );
        self::assertSame(['cancelled', 'cancelled'], array_column($this->seatRows(), 'status'), 'Отменённые места не восстанавливаются');
        self::assertCount(0, $this->history(), 'Ни одно место не подтверждено');
        self::assertSame(0, $this->jobCount(), 'Подтверждений отменённым местам нет');
        self::assertSame('no_seats_confirmed_and_2_cancelled_shares', $this->acceptedRow($notificationId)['result']);

        $refunds = $this->refunds($paymentId);
        self::assertCount(2, $refunds, 'Возвращена доля каждого отменённого места');
        self::assertSame(['cancelled_share', 'cancelled_share'], array_column($refunds, 'reason'));
        self::assertSame(
            array_sum(array_map('intval', array_column($refunds, 'amount_minor'))),
            $this->paymentAmountMinor($paymentId),
            'Списание после каждой отмены возвращается полностью',
        );
    }

    /** @return iterable<string, array{int, string}> */
    public static function oldLinkCases(): iterable
    {
        yield 'часть мест, больше 24 часов' => [1, '+25 hours'];
        yield 'часть мест, меньше 24 часов' => [1, '+2 hours'];
        yield 'все места, меньше 24 часов' => [2, '+2 hours'];
    }

    #[DataProvider('oldLinkCases')]
    #[TestDox('Оплата выданной до HTTP-отмены ссылки возвращает отменённые доли исходному плательщику')]
    public function testOldLinkCaptureAfterCancellationRefundsThePayer(int $cancelledCount, string $startOffset): void
    {
        $this->scenario($this->base()->modify($startOffset));
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $seatsBefore = $this->seatRows();
        $deadline = $seatsBefore[0]['hold_expires_at'];
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$deadline, $this->groupId]);
        $authorToken = $this->sessionToken($this->authorId);
        $colleagueId = $this->seedUser('cancel-seat-0-'.$this->eventId.'@example.org');
        $this->userIds[] = $colleagueId;
        $colleagueToken = $this->sessionToken($colleagueId);
        self::assertNotSame($this->authorId, $colleagueId);

        $gatewayPaymentId = 'gw-old-link-'.$this->eventId;
        $refundDocuments = [];
        $refundPosts = [];
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options) use ($gatewayPaymentId, &$refundDocuments, &$refundPosts): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Внешняя операция выполняется после commit');
            $body = 'POST' === $method ? json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR) : [];
            if ('POST' === $method && str_ends_with($url, '/v1/payments')) {
                self::assertSame(['value' => '198.00', 'currency' => 'RUB'], $body['amount']);
                $document = [
                    'id' => $gatewayPaymentId, 'status' => 'pending', 'paid' => false,
                    'amount' => $body['amount'], 'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                    'description' => $body['description'], 'metadata' => $body['metadata'],
                    'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
                    'created_at' => '2026-11-30T09:00:00Z', 'expires_at' => '2026-11-30T10:00:00Z', 'test' => true,
                ];
            } elseif ('POST' === $method && str_ends_with($url, '/v1/refunds')) {
                self::assertSame($gatewayPaymentId, $body['payment_id'], 'Возврат идёт на исходный платёж автора, а не исполнителю отмены');
                self::assertSame(['value' => '99.00', 'currency' => 'RUB'], $body['amount']);
                $refundPosts[] = $body;
                $id = 'gw-refund-'.count($refundPosts);
                $document = $refundDocuments[$id] = [
                    'id' => $id, 'payment_id' => $body['payment_id'], 'status' => 'succeeded',
                    'amount' => $body['amount'], 'description' => $body['description'], 'created_at' => '2026-11-30T09:00:00Z',
                ];
            } else {
                self::assertSame('GET', $method);
                $document = $refundDocuments[basename($url)];
            }

            return new MockResponse(json_encode($document, JSON_THROW_ON_ERROR), ['response_headers' => ['content-type' => 'application/json']]);
        }));

        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$authorToken);
        $this->client->jsonRequest('POST', '/api/v1/registration-groups/'.$this->groupId.'/payments', ['paymentVersion' => 1]);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $offer = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('http://gateway.test/pay/'.$gatewayPaymentId, $offer['redirectUrl']);
        $paymentId = $offer['paymentId'];

        foreach (array_slice($seatIds, 0, $cancelledCount) as $index => $seatId) {
            $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.(0 === $index ? $colleagueToken : $authorToken));
            $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation');
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        }
        self::assertSame($colleagueId, $this->db->fetchOne('SELECT actor_id FROM registration_cancellation WHERE registration_id = ?', [$seatIds[0]]));
        self::assertSame(0, $this->refundCount($paymentId), 'До факта списания возврата нет');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$authorToken);
        $this->client->request('GET', '/api/v1/registration-groups/'.$this->groupId.'/payment-status');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $status = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($status['offer'], 'Старая ссылка снята с предложения');
        self::assertSame((2 - $cancelledCount) * self::SEAT_PRICE, $status['amountMinor']);

        // Шлюз всё ещё может списать прежнюю сумму по уже открытой ссылке.
        $lastCancellation = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT MAX(cancelled_at) FROM registration_cancellation WHERE registration_id IN (SELECT id FROM registration WHERE group_id = ?)', [$this->groupId]));
        $capturedAt = new \DateTimeImmutable($lastCancellation->modify('+1 second')->format('Y-m-d\TH:i:s.vP'));
        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        [$exitCode, $output] = $this->runApply();
        self::assertSame(0, $exitCode, $output);
        $this->assertPaymentKeepsTheOldAmount($paymentId, $capturedAt, $notificationId);
        $refunds = $this->refunds($paymentId);
        self::assertCount($cancelledCount, $refunds);
        self::assertEqualsCanonicalizing(array_slice($seatIds, 0, $cancelledCount), array_column($refunds, 'registration_id'));
        self::assertSame(array_fill(0, $cancelledCount, 'cancelled_share'), array_column($refunds, 'reason'));
        self::assertSame(array_fill(0, $cancelledCount, (string) self::SEAT_PRICE), array_column($refunds, 'amount_minor'));

        $results = self::getContainer()->get(RecoverRefunds::class)->recover(10);
        self::assertCount($cancelledCount, $results);
        foreach ($results as $result) {
            self::assertSame(RefundRecoveryOutcome::Recovered, $result->outcome);
        }
        self::assertCount($cancelledCount, $refundPosts);
        self::assertSame(array_fill(0, $cancelledCount, 'succeeded'), array_column($this->refunds($paymentId), 'status'));
        self::assertSame(
            1 === $cancelledCount ? ['cancelled', 'confirmed'] : ['cancelled', 'cancelled'],
            array_column($this->seatRows(), 'status'),
        );
        self::assertSame(array_column($seatsBefore, 'price_amount_minor'), array_column($this->seatRows(), 'price_amount_minor'));
        self::assertSame(array_column($seatsBefore, 'hold_expires_at'), array_column($this->seatRows(), 'hold_expires_at'));
        self::assertSame($deadline, $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]));
        self::assertSame($deadline, $this->db->fetchOne('SELECT hold_expires_at::text FROM payment WHERE id = ?', [$paymentId]));
    }

    private function sessionToken(string $userId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$userId, hash('sha256', $token)],
        );

        return $token;
    }

    #[TestDox('Избыточный успех возвращается целиком и не складывается с возвратами долей')]
    public function testExcessSuccessIsRefundedWholeWithoutDuplicatingSeatShares(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $firstCapturedAt = $startsAt->modify('-26 hours');
        $secondCapturedAt = $startsAt->modify('-25 hours');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $startsAt->modify('-27 hours'), $startsAt);
        [$accountedId, $accountedGatewayId] = $this->seedAttempt(
            $seatIds,
            new \DateTimeImmutable('+10 minutes'),
            status: 'succeeded',
            capturedAt: $firstCapturedAt,
        );
        [$excessId, $excessGatewayId] = $this->seedAttempt(
            $seatIds,
            new \DateTimeImmutable('+10 minutes'),
            status: 'succeeded',
            capturedAt: $secondCapturedAt,
        );

        $this->deliverSuccess($accountedId, $accountedGatewayId, $firstCapturedAt);
        $this->runApply();

        self::assertSame(['cancelled', 'confirmed'], array_column($this->seatRows(), 'status'));
        self::assertSame([$accountedId], $this->accountedPaymentIds());
        self::assertSame(['cancelled_share'], array_column($this->refunds($accountedId), 'reason'), 'Учитываемый платёж вернул только долю отменённого места');

        $excessRefunds = $this->refunds($excessId);
        self::assertCount(1, $excessRefunds, 'Доли избыточного платежа не возвращаются отдельно');
        self::assertSame('excess_payment', $excessRefunds[0]['reason']);
        self::assertSame('payment', $excessRefunds[0]['scope']);
        self::assertSame($this->paymentAmountMinor($excessId), (int) $excessRefunds[0]['amount_minor']);
        self::assertSame(
            self::SEAT_PRICE + $this->paymentAmountMinor($excessId),
            (int) $this->db->fetchOne('SELECT COALESCE(sum(amount_minor), 0)::text FROM refund WHERE payment_id IN (?, ?)', [$accountedId, $excessId]),
            'Возвраты не превышают списанное по каждому платежу',
        );

        $repeatId = $this->deliverSuccess($excessId, $excessGatewayId, $secondCapturedAt, 1);
        $this->runApply();

        self::assertSame(['cancelled_share'], array_column($this->refunds($accountedId), 'reason'));
        self::assertCount(1, $this->refunds($excessId), 'Повтор избыточного успеха не создаёт второй возврат');
        self::assertSame([$accountedId], $this->accountedPaymentIds(), 'Учитываемое списание не подменяется');
        self::assertSame('refund_reserved_excess_payment', $this->acceptedRow($repeatId)['result']);
    }

    #[TestDox('Отменённое место без снимка отмены не превращается в догадку о деньгах')]
    public function testCancelledSeatWithoutSnapshotIsDiagnosedInsteadOfRefunded(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $capturedAt = $startsAt->modify('-26 hours');

        $this->scenario($startsAt);
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $this->cancelSeat($seatIds[0], $startsAt->modify('-27 hours'), $startsAt);
        $this->db->executeStatement('DELETE FROM registration_cancellation WHERE registration_id = ?', [$seatIds[0]]);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));
        $before = $this->paymentSnapshot($paymentId);

        $notificationId = $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        [$exitCode, $output] = $this->runApply();

        self::assertSame(1, $exitCode, $output);
        self::assertSame($before, $this->paymentSnapshot($paymentId), 'Списание не учтено без основания возврата');
        self::assertSame(0, $this->refundCount($paymentId));
        self::assertSame([], $this->history(), 'Места не подтверждены частично');
        self::assertSame(0, $this->jobCount());
        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('failed', $accepted['processing_status']);
        self::assertSame('cancellation_snapshot_missing', $accepted['last_error']);
    }

    #[TestDox('Повторы отмены, worker и webhook после потерянного ответа возвращают одну долю одним ключом')]
    public function testCancellationRefundCoverageSurvivesLostResponseAndRestart(): void
    {
        $this->scenario($this->base()->modify('+48 hours'));
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $capturedAt = $this->base()->modify('-1 minute');
        $documents = [];
        $posts = [];
        $loseResponse = true;
        $gateway = new MockHttpClient(function (string $method, string $url, array $options) use (&$documents, &$posts, &$loseResponse): MockResponse {
            self::assertFalse($this->db->isTransactionActive());
            if ('POST' === $method) {
                self::assertStringEndsWith('/v1/refunds', $url);
                $key = $this->refundRequestKey($options);
                $body = (string) $options['body'];
                $posts[] = ['key' => $key, 'body' => $body];
                $request = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                $id = 'gw-coverage-'.substr(hash('sha256', $key), 0, 40);
                $documents[$id] ??= ['id' => $id, 'status' => 'succeeded', 'created_at' => '2026-11-30T09:00:00Z'] + $request;
                if ($loseResponse) {
                    throw new TransportException('timeout_commit');
                }
            } else {
                self::assertSame('GET', $method);
                $id = basename($url);
            }

            return new MockResponse(json_encode($documents[$id], JSON_THROW_ON_ERROR));
        });
        self::getContainer()->set('http_client', $gateway);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));
        $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);

        $token = $this->sessionToken($this->authorId);
        // Первый ответ клиент не использует: повтор восстанавливает принятое решение.
        $this->cancelForCoverage($seatIds[0], $token, 'lost-cancellation-response');
        $cancellation = $this->cancelForCoverage($seatIds[0], $token, 'lost-cancellation-response');
        $seats = $this->seatRows();
        $history = $this->history();
        $version = $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]);
        $intent = $this->coverageIntents($paymentId);
        self::assertCount(1, $intent);
        self::assertSame('reserved', $this->refunds($paymentId)[0]['status']);
        $this->runCoverageRefundWorker();
        self::assertSame('uncertain', $this->refunds($paymentId)[0]['status']);
        self::assertCount(1, $documents, 'Шлюз выполнил возврат, хотя ответ потерян');
        self::assertSame($intent, $this->coverageIntents($paymentId));
        self::assertSame($cancellation, $this->cancelForCoverage($seatIds[0], $token));
        $this->assertCoverageAmounts([$paymentId => self::SEAT_PRICE]);

        $oldKernel = self::$kernel;
        $oldConnection = $this->db;
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        self::assertNotSame($oldKernel, self::$kernel);
        self::assertNotSame($oldConnection, $this->db);
        $loseResponse = false;
        self::getContainer()->set('http_client', $gateway);
        $this->runCoverageRefundWorker();
        self::assertSame('succeeded', $this->refunds($paymentId)[0]['status']);
        self::assertSame([
            ['key' => $intent[0]['idempotency_key'], 'body' => $intent[0]['body']],
            ['key' => $intent[0]['idempotency_key'], 'body' => $intent[0]['body']],
        ], $posts, 'После рестарта отправлены исходные ключ и точные байты POST');
        self::assertCount(1, $documents, 'Повтор POST восстанавливает один внешний возврат');

        $refundBody = json_encode([
            'id' => 'wh-'.$this->eventId.'-refund', 'type' => 'notification', 'event' => 'refund.succeeded',
            'created_at' => '2026-11-30T09:10:00Z', 'object' => array_values($documents)[0],
        ], JSON_THROW_ON_ERROR);
        $this->deliverCoverageRefund($refundBody);
        $this->deliverCoverageRefund($refundBody);
        $refundDocument = json_decode($refundBody, true, 512, JSON_THROW_ON_ERROR);
        $refundDocument['id'] .= '-redelivered';
        $this->deliverCoverageRefund(json_encode($refundDocument, JSON_THROW_ON_ERROR));
        $this->deliverSuccess($paymentId, $gatewayPaymentId, $capturedAt);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('refund_already_succeeded', $output);
        $this->runCoverageRefundWorker();
        self::assertCount(2, $posts, 'Завершённый возврат worker больше не отправляет');
        self::assertSame($cancellation, $this->cancelForCoverage($seatIds[0], $token, 'another-key'));
        self::assertSame($intent, $this->coverageIntents($paymentId));
        self::assertSame($seats, $this->seatRows());
        self::assertSame($history, $this->history());
        self::assertSame($version, $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$this->groupId]));
        $this->assertCoverageAmounts([$paymentId => self::SEAT_PRICE]);
    }

    #[TestDox('Два частичных возврата отмены и полный избыточный возврат покрывают каждый платёж отдельно')]
    public function testCancellationRefundCoverageSeparatesPartialAndExcessPayments(): void
    {
        $this->scenario($this->base()->modify('+48 hours'));
        $this->installCoverageSuccessGateway();
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        $capturedAt = $this->base()->modify('-2 minutes');
        [$accountedId, $accountedGatewayId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'), status: 'succeeded', capturedAt: $capturedAt);
        [$excessId, $excessGatewayId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'), status: 'succeeded', capturedAt: $capturedAt->modify('+1 second'));
        $this->deliverSuccess($accountedId, $accountedGatewayId, $capturedAt);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        $token = $this->sessionToken($this->authorId);
        $first = $this->cancelForCoverage($seatIds[0], $token);
        $firstIntents = $this->coverageIntents($accountedId);
        $excessIntents = $this->coverageIntents($excessId);
        self::assertSame(['cancelled_share'], array_column($this->refunds($accountedId), 'reason'));
        self::assertSame(['excess_payment'], array_column($this->refunds($excessId), 'reason'));
        $this->assertCoverageAmounts([$accountedId => self::SEAT_PRICE, $excessId => 2 * self::SEAT_PRICE]);
        $this->runCoverageRefundWorker();
        self::assertSame(['succeeded'], array_column($this->refunds($accountedId), 'status'));
        self::assertSame(['succeeded'], array_column($this->refunds($excessId), 'status'));

        // Следующая отмена покрывает соседнюю долю после завершения первой.
        $second = $this->cancelForCoverage($seatIds[1], $token);
        self::assertSame($first, $this->cancelForCoverage($seatIds[0], $token, 'repeat-first'));
        self::assertSame($second, $this->cancelForCoverage($seatIds[1], $token, 'repeat-second'));
        $this->deliverSuccess($accountedId, $accountedGatewayId, $capturedAt);
        $this->deliverSuccess($excessId, $excessGatewayId, $capturedAt->modify('+1 second'));
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        $this->runCoverageRefundWorker();
        $this->runCoverageRefundWorker();
        $refunds = $this->refunds($accountedId);
        self::assertCount(2, $refunds);
        self::assertEqualsCanonicalizing($seatIds, array_column($refunds, 'registration_id'));
        self::assertSame(['cancelled_share', 'cancelled_share'], array_column($refunds, 'reason'));
        self::assertSame(['succeeded', 'succeeded'], array_column($refunds, 'status'));
        self::assertContains($firstIntents[0], $this->coverageIntents($accountedId));
        self::assertSame($excessIntents, $this->coverageIntents($excessId));
        self::assertSame([$accountedId], $this->accountedPaymentIds());
        self::assertSame(['cancelled', 'cancelled'], array_column($this->seatRows(), 'status'));
        $this->assertCoverageAmounts([$accountedId => 2 * self::SEAT_PRICE, $excessId => 2 * self::SEAT_PRICE]);
    }

    #[TestDox('Полный автоматический возврат после начала включает отменённые доли без отдельных возвратов')]
    public function testCancellationRefundCoverageDoesNotAddSharesToAutomaticWholeRefund(): void
    {
        $startsAt = $this->base()->modify('+48 hours');
        $this->scenario($startsAt);
        $this->installCoverageSuccessGateway();
        $seatIds = $this->heldSeats(['Анна', 'Борис']);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds, new \DateTimeImmutable('+10 minutes'));
        $token = $this->sessionToken($this->authorId);
        $cancellations = [];
        foreach ($seatIds as $seatId) {
            $cancellations[$seatId] = $this->cancelForCoverage($seatId, $token);
        }
        $seats = $this->seatRows();
        $history = $this->history();
        $this->deliverSuccess($paymentId, $gatewayPaymentId, $startsAt);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        self::assertSame(['capture_after_start'], array_column($this->refunds($paymentId), 'reason'));
        self::assertSame(['payment'], array_column($this->refunds($paymentId), 'scope'));
        self::assertNull($this->refunds($paymentId)[0]['registration_id']);
        $intent = $this->coverageIntents($paymentId);
        $this->assertCoverageAmounts([$paymentId => 2 * self::SEAT_PRICE]);
        $this->runCoverageRefundWorker();

        foreach ($cancellations as $seatId => $cancellation) {
            self::assertSame($cancellation, $this->cancelForCoverage($seatId, $token, 'repeat-'.$seatId));
        }
        $this->deliverSuccess($paymentId, $gatewayPaymentId, $startsAt);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        $this->runCoverageRefundWorker();
        self::assertSame($intent, $this->coverageIntents($paymentId));
        self::assertSame(['succeeded'], array_column($this->refunds($paymentId), 'status'));
        self::assertSame($seats, $this->seatRows());
        self::assertSame($history, $this->history());
        $this->assertCoverageAmounts([$paymentId => 2 * self::SEAT_PRICE]);
    }

    /** @return array<string, mixed> */
    private function cancelForCoverage(string $seatId, string $token, ?string $key = null): array
    {
        $this->client->request('POST', '/api/v1/registrations/'.$seatId.'/cancellation', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            'HTTP_IDEMPOTENCY_KEY' => $key ?? '',
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['cancellation'];
    }

    /** @return list<array<string, mixed>> */
    private function coverageIntents(string $paymentId): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT id::text, idempotency_key, convert_from(request_body, 'UTF8') AS body FROM refund WHERE payment_id = ? ORDER BY id",
            [$paymentId],
        );
    }

    /** @param array<string, int> $expectedByPayment */
    private function assertCoverageAmounts(array $expectedByPayment): void
    {
        foreach ($expectedByPayment as $paymentId => $expected) {
            $amount = (int) $this->db->fetchOne(
                "SELECT COALESCE(sum(amount_minor), 0)::text FROM refund WHERE payment_id = ? AND status IN ('reserved', 'uncertain', 'succeeded')",
                [$paymentId],
            );
            self::assertSame($expected, $amount, 'Покрытие конкретного платежа '.$paymentId);
            self::assertLessThanOrEqual($this->paymentAmountMinor($paymentId), $amount, 'По каждому платежу возвращено не больше списанного');
        }
    }

    private function runCoverageRefundWorker(): void
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:payment:refund'));
        self::assertSame(0, $tester->execute(['--once' => true, '--limit' => 10]), $tester->getDisplay());
    }

    /** @param array<string, mixed> $options */
    private function refundRequestKey(array $options): string
    {
        foreach ($options['headers'] as $header) {
            if (0 === strncasecmp($header, 'Idempotency-Key:', 16)) {
                return trim(substr($header, 16));
            }
        }
        self::fail('Возврат отправлен без устойчивого ключа');
    }

    private function installCoverageSuccessGateway(): void
    {
        $documents = [];
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options) use (&$documents): MockResponse {
            self::assertFalse($this->db->isTransactionActive());
            if ('POST' === $method) {
                self::assertStringEndsWith('/v1/refunds', $url);
                $id = 'gw-coverage-'.substr(hash('sha256', $this->refundRequestKey($options)), 0, 40);
                $documents[$id] ??= ['id' => $id, 'status' => 'succeeded', 'created_at' => '2026-11-30T09:00:00Z']
                    + json_decode((string) $options['body'], true, 512, JSON_THROW_ON_ERROR);
            } else {
                self::assertSame('GET', $method);
                $id = basename($url);
            }

            return new MockResponse(json_encode($documents[$id], JSON_THROW_ON_ERROR));
        }));
    }

    private function deliverCoverageRefund(string $body): void
    {
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_GATEWAY_EVENT_ID' => $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $this->gatewaySecret()),
        ], $body);
        self::assertSame(202, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    private function scenario(\DateTimeImmutable $startsAt): void
    {
        $this->eventId = 'cancel-'.bin2hex(random_bytes(5));
        $this->eventIds[] = $this->eventId;
        $this->seedEvent($this->eventId, [
            'capacity' => 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            'startsAt' => $startsAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
        ]);
        $this->authorId = $this->seedUser('cancel-author-'.$this->eventId.'@example.org');
        $this->userIds[] = $this->authorId;
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
    }

    private function base(): \DateTimeImmutable
    {
        $now = new \DateTimeImmutable();

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'));
    }

    private function cancelAt(string $seatId, \DateTimeImmutable $cancelledAt): void
    {
        // Как в CancellationBoundaryTest, подменяем только часы команды,
        // сохраняя настоящие транзакцию, блокировки, ORM и финансовую политику.
        $connection = DriverManager::getConnection(array_replace($this->db->getParams(), [
            'wrapperClass' => CancellationPaymentRaceConnection::class,
        ]), $this->db->getConfiguration());
        self::assertInstanceOf(CancellationPaymentRaceConnection::class, $connection);
        $connection->platform = $this->db->getDatabasePlatform();
        $connection->now = $this->exact($cancelledAt);
        $manager = new EntityManager($connection, self::getContainer()->get(EntityManagerInterface::class)->getConfiguration());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $registry->method('resetManager')->willReturn($manager);
        $payments = new PaymentRepository($connection);
        $command = new CancelRegistration(
            $registry, self::getContainer()->get(RegistrationAccess::class), new ChangeGroupPaymentComposition($manager),
            new PlanCancellationPayment(
                $registry, $payments, new ReserveRefundIntent($registry, $payments, new RefundRepository($connection)),
            ),
        );

        try {
            $command->cancel(new Participant($this->authorId, 'cancel-author-'.$this->eventId.'@example.org', [], '', ''), $seatId);
        } finally {
            $manager->clear();
            $connection->close();
        }
    }

    /** @return list<string> */
    private function heldSeats(array $names): array
    {
        $holdExpiresAt = new \DateTimeImmutable('+10 minutes');
        $ids = [];
        foreach ($names as $index => $name) {
            $id = $this->uuid();
            $email = 'cancel-seat-'.$index.'-'.$this->eventId.'@example.org';
            $this->db->executeStatement(
                'INSERT INTO registration (id, event_id, group_id, created_by, normalized_email, participant_email_snapshot,
                     participant_name_snapshot, status, price_amount_minor, price_currency, hold_created_at, hold_expires_at,
                     confirmed_at, cancelled_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?, ?)',
                [
                    $id,
                    $this->eventId,
                    $this->groupId,
                    $this->authorId,
                    strtolower(trim($email)),
                    $email,
                    $name,
                    'pending_payment',
                    self::SEAT_PRICE,
                    'RUB',
                    $holdExpiresAt->modify('-15 minutes')->format('Y-m-d H:i:sP'),
                    $holdExpiresAt->format('Y-m-d H:i:sP'),
                    (new \DateTimeImmutable('-20 minutes'))->modify('+'.$index.' seconds')->format('Y-m-d H:i:sP'),
                    (new \DateTimeImmutable('-20 minutes'))->modify('+'.$index.' seconds')->format('Y-m-d H:i:sP'),
                ],
            );
            $ids[] = $id;
        }

        return $ids;
    }

    /** Принятая отмена: освобождение места, снимок фактов и новая версия состава. */
    private function cancelSeat(string $seatId, \DateTimeImmutable $cancelledAt, \DateTimeImmutable $startsAtAtCancellation): void
    {
        $this->db->executeStatement(
            "UPDATE registration SET status = 'cancelled', cancelled_at = ?, hold_created_at = NULL, hold_expires_at = NULL WHERE id = ?",
            [$this->exact($cancelledAt), $seatId],
        );
        $this->db->executeStatement(
            'INSERT INTO registration_cancellation (cancellation_id, registration_id, actor_id, cancelled_at,
                 starts_at_at_cancellation, event_source_version, refund_window)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?)',
            [
                $seatId,
                $this->authorId,
                $this->exact($cancelledAt),
                $startsAtAtCancellation->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'),
                (int) $this->db->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$this->eventId]),
                CancellationRefundWindow::between($cancelledAt, $startsAtAtCancellation)->value,
            ],
        );
        $this->db->executeStatement('UPDATE registration_group SET payment_version = payment_version + 1 WHERE id = ?', [$this->groupId]);
    }

    /** @return array{string, string} */
    private function seedAttempt(
        array $seatIds,
        \DateTimeImmutable $holdExpiresAt,
        int $paymentVersion = 1,
        string $status = 'pending',
        ?\DateTimeImmutable $capturedAt = null,
    ): array {
        $paymentId = $this->uuid();
        $gatewayPaymentId = 'gw-cancel-'.$this->eventId.'-'.bin2hex(random_bytes(4));
        $amountMinor = self::SEAT_PRICE * count($seatIds);
        $attemptNumber = 1 + (int) $this->db->fetchOne('SELECT COALESCE(MAX(attempt_number), 0) FROM payment WHERE group_id = ?', [$this->groupId]);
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
                                  gateway_payment_id, redirect_url, captured_at)
             VALUES (?, ?, ?, ?, ?, ?, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), ?, false, 'not_required', ?, ?, ?)",
            [
                $paymentId,
                $this->groupId,
                $paymentVersion,
                $attemptNumber,
                $holdExpiresAt->format('Y-m-d H:i:sP'),
                $amountMinor,
                'eh-cancel-'.bin2hex(random_bytes(8)),
                $requestBody,
                $status,
                $gatewayPaymentId,
                'http://gateway.test/pay/'.$gatewayPaymentId,
                null === $capturedAt ? null : $this->exact($capturedAt),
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

    private function deliverSuccess(
        string $paymentId,
        string $gatewayPaymentId,
        \DateTimeImmutable|string $capturedAt,
        int $paymentVersion = 1,
    ): string {
        $amountMinor = $this->paymentAmountMinor($paymentId);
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
                'captured_at' => is_string($capturedAt) ? $capturedAt : $capturedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                'test' => true,
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $document = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->client->request('POST', self::CALLBACK, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GATEWAY_EVENT_ID' => (string) $document['id'],
            'HTTP_X_GATEWAY_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $this->gatewaySecret()),
        ], $body);
        self::assertSame(202, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        return (string) $document['id'];
    }

    /** @return array{int, string} */
    private function runApply(): array
    {
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::APPLY), 'Команда воркера зарегистрирована');
        $tester = new CommandTester($application->find(self::APPLY));
        $exitCode = $tester->execute(['--once' => true, '--limit' => 10]);

        return [$exitCode, $tester->getDisplay()];
    }

    private function assertCancelledSeatStaysCancelled(string $cancelledId, string $remainingId, array $before): void
    {
        $after = array_column($this->seatRows(), 'status', 'id');
        self::assertSame('cancelled', $after[$cancelledId], 'Отменённое место не восстанавливается');
        self::assertSame('confirmed', $after[$remainingId], 'Оставшееся место подтверждено');

        $holds = array_column($this->seatRows(), 'hold_expires_at', 'id');
        self::assertSame(array_column($before, 'hold_expires_at', 'id')[$remainingId], $holds[$remainingId], 'Исходный срок брони сохранён');
        self::assertSame(
            array_column($before, 'hold_created_at', 'id')[$remainingId],
            array_column($this->seatRows(), 'hold_created_at', 'id')[$remainingId],
            'Факты брони не переписаны',
        );

        self::assertSame([['from' => 'pending_payment', 'to' => 'confirmed']], $this->history(), 'Подтверждено только оставшееся место');
        self::assertCount(1, $this->confirmedJobs(), 'Письмо о подтверждении получил только оставшийся участник');
        self::assertSame(1, $this->summaryJobCount());
    }

    private function assertPaymentKeepsTheOldAmount(string $paymentId, \DateTimeImmutable $capturedAt, string $notificationId): void
    {
        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $payment['status']);
        self::assertNotNull($payment['accounted_at'], 'Списание учтено один раз');
        self::assertSame(
            $capturedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            $payment['captured_at'],
            'Точное время списания сохранено',
        );
        self::assertSame((string) (2 * self::SEAT_PRICE), $payment['amount_minor'], 'Списана прежняя сумма заявки');
        self::assertNotSame('', (string) $this->acceptedRow($notificationId)['payment_id'], 'Уведомление связано с попыткой');
    }

    private function assertCancelledShareRefund(string $paymentId, string $cancelledSeatId, bool $expected): void
    {
        $refunds = $this->refunds($paymentId);
        if (!$expected) {
            self::assertSame([], $refunds, 'Внутри 24 часов возврат не назначается');

            return;
        }

        self::assertCount(1, $refunds, 'Возвращена доля отменённого места');
        self::assertSame('cancelled_share', $refunds[0]['reason']);
        self::assertSame('seat', $refunds[0]['scope']);
        self::assertSame($cancelledSeatId, $refunds[0]['registration_id']);
        self::assertSame((string) self::SEAT_PRICE, $refunds[0]['amount_minor'], 'Возвращается сохранённая доля, а не текущая цена события');
        self::assertSame('reserved', $refunds[0]['status'], 'Возврат назначен плательщику исходного платежа');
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

    /** @return array{cancelled_at: string, starts_at_at_cancellation: string, refund_window: string} */
    private function cancellationSnapshot(string $seatId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS cancelled_at,
                    to_char(starts_at_at_cancellation AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS starts_at_at_cancellation,
                    refund_window
             FROM registration_cancellation WHERE registration_id = ?",
            [$seatId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function paymentAmountMinor(string $paymentId): int
    {
        return (int) $this->db->fetchOne('SELECT amount_minor::text FROM payment WHERE id = ?', [$paymentId]);
    }

    /** @return list<string> */
    private function accountedPaymentIds(): array
    {
        return array_map('strval', $this->db->fetchFirstColumn(
            'SELECT id::text FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL ORDER BY attempt_number',
            [$this->groupId],
        ));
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
            "SELECT count(*) FROM email_delivery WHERE deduplication_key = ?",
            ['registration-group:'.$this->groupId.':summary'],
        );
    }

    private function jobCount(): int
    {
        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM email_delivery
             WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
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

    private function exact(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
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

final class CancellationPaymentRaceConnection extends Connection
{
    public string $now;
    public AbstractPlatform $platform;

    public function getDatabasePlatform(): AbstractPlatform
    {
        return $this->platform;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        return 'SELECT clock_timestamp()' === $query ? $this->now : parent::fetchOne($query, $params, $types);
    }
}

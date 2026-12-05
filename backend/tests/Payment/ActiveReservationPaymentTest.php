<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Identity\Participant;
use App\Management\RegistrationTimeline;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Task 1.5 only: applying a verified signed result to an active reservation.
 *
 * Every scenario uses the real entry points: the gateway notification is posted
 * to the signed callback (so the inbox row is the genuine accepted one) and the
 * application is driven by the payment worker command, exactly as it runs in
 * production. Nothing here asserts a getter of a stub: the checked facts are the
 * stored money, seats, history, queued letters and inbox diagnostics.
 *
 * Late capture, an expired reservation, a changed composition, refunds and
 * competing attempts are not implemented by this task, so those deliveries must
 * stay durable and pending instead of being applied, restored, refunded,
 * confirmed or dropped. The rollback scenario blocks the real summary letter with
 * a per-test database trigger, so only a genuinely rolled-back transaction can
 * leave no accounting, seat, history or mail behind.
 */
#[TestDox('Применение проверенного результата оплаты к действующему резерву')]
final class ActiveReservationPaymentTest extends WebTestCase
{
    use RegistrationFixtures;

    private const string CALLBACK = '/_internal/payment/notifications';
    private const string DEFAULT_GATEWAY_SECRET = 'test_secret_change_me';
    private const string APPLY_COMMAND = 'app:payment:apply';

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $groupId;
    private string $holdExpiresAt;
    /** @var list<string> */
    private array $eventIds = [];
    /** @var list<string> */
    private array $userIds = [];
    /** @var list<array<string, mixed>> */
    private array $gatewayRequests = [];
    private MockHttpClient $gateway;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One booted kernel for the whole scenario: the accepted inbox row, the
        // worker transaction and the follow-up HTTP requests must see each other.
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);

        $this->eventId = 'pay-apply-'.bin2hex(random_bytes(5));
        $this->eventIds = [$this->eventId];
        $this->seedEvent($this->eventId, [
            'capacity' => 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            'startsAt' => (new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:sP'),
        ]);
        $this->authorId = $this->seedUser('pay-apply-author-'.$this->eventId.'@example.org');
        $this->userIds = [$this->authorId];
        $this->groupId = $this->seedGroup($this->eventId, $this->authorId);
        $this->holdExpiresAt = (new \DateTimeImmutable('+15 minutes'))->format('Y-m-d H:i:sP');
        $this->db->executeStatement(
            'UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?',
            [$this->holdExpiresAt, $this->groupId],
        );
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
            $this->db->executeStatement('DELETE FROM payment_breakdown WHERE payment_id IN (SELECT p.id FROM payment p WHERE p.group_id IN ('.$groups.'))', [$eventId]);
            $this->db->executeStatement('DELETE FROM payment WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_request_key WHERE group_id IN ('.$groups.')', [$eventId]);
            $this->db->executeStatement('DELETE FROM registration_history WHERE registration_id IN (SELECT id FROM registration WHERE event_id = ?)', [$eventId]);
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

    #[TestDox('Оплаченная группа подтверждается одной транзакцией с точными деньгами, историей и письмами')]
    public function testActiveReservationIsConfirmedAtomically(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds);
        $before = $this->seatSnapshot();
        self::assertSame(['pending_payment', 'pending_payment'], array_column($before, 'status'));
        // The gateway reports its own capture instant with microseconds; a
        // second- or float-truncated value would show up in the assertions below.
        $capturedAt = $this->gatewayInstant('-2 minutes', '654321');

        $notificationId = $this->deliver($this->paymentNotification('payment.succeeded', $paymentId, $gatewayPaymentId, $capturedAt));
        $this->runApply();

        $seats = $this->seatSnapshot();
        self::assertSame(['confirmed', 'confirmed'], array_column($seats, 'status'));
        // Only the confirmation state may change: the saved price and the
        // original hold facts stay exactly as they were reserved.
        $preserved = static fn (array $seat): array => [
            'id' => $seat['id'],
            'price_amount_minor' => $seat['price_amount_minor'],
            'price_currency' => $seat['price_currency'],
            'hold_created_at' => $seat['hold_created_at'],
            'hold_expires_at' => $seat['hold_expires_at'],
            'created_at' => $seat['created_at'],
        ];
        self::assertSame(array_map($preserved, $before), array_map($preserved, $seats));
        self::assertCount(2, array_filter(array_column($seats, 'confirmed_at')));
        self::assertCount(2, $seatIds);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM registration WHERE event_id = ?', [$this->eventId]), 'Новое место не занято');

        $payment = $this->paymentSnapshot($paymentId);
        self::assertSame('succeeded', $payment['status']);
        self::assertFalse((bool) $payment['offered']);
        self::assertSame($this->expectedUtc($capturedAt), $payment['captured_at'], 'Время списания сохранено с микросекундами');
        self::assertNotNull($payment['accounted_at']);
        self::assertNotNull($payment['webhook_received_at']);
        self::assertSame(19800, (int) $payment['amount_minor']);

        self::assertSame([
            ['from' => 'pending_payment', 'to' => 'confirmed'],
            ['from' => 'pending_payment', 'to' => 'confirmed'],
        ], $this->history());
        $this->assertConfirmationJobs($seatIds);
        self::assertSame(3, $this->jobCount(), 'По письму каждому участнику и сводка представителю');

        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('processed', $accepted['processing_status']);
        self::assertSame('confirmed_2_seats', $accepted['result']);
        self::assertNull($accepted['last_error']);
        self::assertNotNull($accepted['processed_at']);
        self::assertSame($paymentId, $accepted['payment_id']);
    }

    #[TestDox('Повторный успех, устаревшая отмена и противоречивое время списания не меняют учтённый результат')]
    public function testRepeatedSuccessAndOutdatedCancellationKeepOneTransition(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds);
        $capturedAt = $this->gatewayInstant('-2 minutes', '123456');

        $firstId = $this->deliver($this->paymentNotification('payment.succeeded', $paymentId, $gatewayPaymentId, $capturedAt));
        $this->runApply();
        $accounted = $this->paymentSnapshot($paymentId);
        $confirmed = $this->seatSnapshot();
        $jobs = $this->jobCount();

        // The same signed success repeated under a different notification id is
        // not deduplicated by the inbox, so the application itself must keep one
        // accounted success, one history entry per seat and one set of letters.
        $repeatId = $this->deliver($this->paymentNotification('payment.succeeded', $paymentId, $gatewayPaymentId, $capturedAt));
        // A refusal that arrives after the capture cannot undo the money.
        $canceledId = $this->deliver($this->paymentNotification('payment.canceled', $paymentId, $gatewayPaymentId));
        $this->runApply();

        self::assertSame($accounted, $this->paymentSnapshot($paymentId), 'Попытка не изменилась');
        self::assertSame($confirmed, $this->seatSnapshot(), 'Места не изменились');
        self::assertSame($jobs, $this->jobCount(), 'Второй набор писем не создан');
        self::assertCount(2, $this->history());
        self::assertSame('succeeded', $accounted['status']);
        self::assertNotNull($accounted['accounted_at']);

        self::assertSame('processed', $this->acceptedRow($firstId)['processing_status']);
        self::assertSame('already_accounted', $this->acceptedRow($repeatId)['result']);
        self::assertSame('succeeded_payment_not_downgraded', $this->acceptedRow($canceledId)['result']);
        self::assertSame('processed', $this->acceptedRow($canceledId)['processing_status']);

        // Another delivery of the same gateway payment reports a different
        // capture instant. That instant is a fact of the payment, not a value to
        // keep the earliest of: the committed decision is not rewritten and the
        // contradiction is only diagnosed.
        $conflictingId = $this->deliver($this->paymentNotification(
            'payment.succeeded',
            $paymentId,
            $gatewayPaymentId,
            $this->gatewayInstant('-90 minutes', '999999'),
        ));
        $this->runApply();

        $afterConflict = $this->paymentSnapshot($paymentId);
        self::assertSame($this->expectedUtc($capturedAt), $afterConflict['captured_at'], 'Время списания не перезаписано');
        self::assertSame($accounted['status'], $afterConflict['status']);
        self::assertSame($accounted['accounted_at'], $afterConflict['accounted_at']);
        self::assertSame($accounted['amount_minor'], $afterConflict['amount_minor']);
        self::assertSame('open', $afterConflict['review_status'], 'Противоречие оставлено на разбор');
        self::assertSame('captured_at_conflict', $afterConflict['review_reason']);
        self::assertSame($confirmed, $this->seatSnapshot(), 'Места не изменены');
        self::assertSame($jobs, $this->jobCount(), 'Письма не добавлены');
        self::assertCount(2, $this->history());
        $conflicting = $this->acceptedRow($conflictingId);
        self::assertSame('processed', $conflicting['processing_status']);
        self::assertSame('captured_at_conflict', $conflicting['result']);
    }

    #[TestDox('Отмена шлюза освобождает предложение, сохраняет срок, старый повтор ключа и запрет после истечения')]
    public function testSignedCancellationReleasesTheOfferWithinTheOriginalHold(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        $token = $this->session($this->authorId);
        $this->useGateway();
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);

        $this->postPayment('client-cancel-'.$this->eventId, 1);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $first = $this->json();
        $firstPaymentId = (string) $first['paymentId'];
        $firstGatewayId = $this->gatewayPaymentId($firstPaymentId);
        $deadline = (string) $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]);

        $notificationId = $this->deliver($this->paymentNotification('payment.canceled', $firstPaymentId, $firstGatewayId));
        $this->runApply();

        $canceled = $this->paymentSnapshot($firstPaymentId);
        self::assertSame('failed', $canceled['status']);
        self::assertFalse((bool) $canceled['offered']);
        self::assertNull($canceled['redirect_url']);
        self::assertNull($canceled['accounted_at']);
        self::assertSame('processed', $this->acceptedRow($notificationId)['processing_status']);
        self::assertSame('offer_released', $this->acceptedRow($notificationId)['result']);
        // The reservation is untouched: the same deadline and the same seats.
        self::assertSame($deadline, (string) $this->db->fetchOne('SELECT hold_expires_at::text FROM registration_group WHERE id = ?', [$this->groupId]));
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatSnapshot(), 'status'));
        self::assertSame(0, $this->jobCount());

        // A deliberate new attempt may start only because the original hold is
        // still live, and it keeps the original deadline.
        $this->postPayment('client-new-'.$this->eventId, 1);
        self::assertSame(201, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $second = $this->json();
        $secondPaymentId = (string) $second['paymentId'];
        self::assertNotSame($firstPaymentId, $secondPaymentId);
        self::assertSame(2, $second['attemptNumber']);
        self::assertSame(19800, $second['amountMinor']);
        self::assertSame((new \DateTimeImmutable($deadline))->getTimestamp(), (new \DateTimeImmutable((string) $second['holdExpiresAt']))->getTimestamp());
        self::assertNotNull($second['redirectUrl']);

        // A replay of the original client key stays bound to the original
        // attempt instead of following the new one.
        $this->postPayment('client-cancel-'.$this->eventId, 1);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $replay = $this->json();
        self::assertSame($firstPaymentId, $replay['paymentId']);
        self::assertSame('failed', $replay['status']);
        self::assertNull($replay['redirectUrl']);
        self::assertCount(2, $this->gatewayRequests, 'Новая ссылка выдана один раз');

        // The second attempt is closed by its own signed refusal too, so the
        // expired reservation has nothing to offer; a new attempt is refused
        // without any gateway call.
        $this->deliver($this->paymentNotification('payment.canceled', $secondPaymentId, $this->gatewayPaymentId($secondPaymentId)));
        $this->runApply();
        $this->db->executeStatement(
            "UPDATE registration_group SET hold_expires_at = now() - interval '1 minute' WHERE id = ?",
            [$this->groupId],
        );
        $this->postPayment('client-late-'.$this->eventId, 1);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        self::assertSame('payment_not_available', $this->json()['error']['code'] ?? null);
        self::assertSame('hold_expired', $this->json()['error']['details']['reason'] ?? null);
        self::assertCount(2, $this->gatewayRequests);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM payment WHERE group_id = ?', [$this->groupId]));
    }

    #[TestDox('История отказа и последующего успеха одной попытки использует только соответствующие валидные уведомления')]
    public function testHistoryDatesCanceledThenSucceededFromTheirOwnNotifications(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds);
        $admin = new Participant($this->authorId, 'admin@example.org', ['ROLE_ADMIN'], '', '');
        $read = function () use ($admin, $seatIds, $paymentId): array {
            $history = self::getContainer()->get(RegistrationTimeline::class)->page($admin, $seatIds[0], 'ru', 1, 100);
            self::assertNotNull($history);

            return array_column(array_filter($history->timeline,
                static fn (array $fact): bool => 'payment' === $fact['kind'] && $paymentId === $fact['operationId'],
            ), null, 'toStatus');
        };

        $canceledId = $this->deliver($this->paymentNotification('payment.canceled', $paymentId, $gatewayPaymentId));
        $this->db->executeStatement("UPDATE payment_webhook SET received_at = '2026-01-02 10:00:00+00' WHERE gateway_event_id = ?", [$canceledId]);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        self::assertSame('offer_released', $this->acceptedRow($canceledId)['result']);
        $declined = $read()['failed'];

        $capturedAt = $this->gatewayInstant('-1 minute', '123456');
        $successId = $this->deliver($this->paymentNotification('payment.succeeded', $paymentId, $gatewayPaymentId, $capturedAt));
        $this->db->executeStatement("UPDATE payment_webhook SET received_at = '2026-01-02 11:00:00+00' WHERE gateway_event_id = ?", [$successId]);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        self::assertSame('confirmed_2_seats', $this->acceptedRow($successId)['result']);

        $conflictId = $this->deliver($this->paymentNotification('payment.succeeded', $paymentId, $gatewayPaymentId, $this->gatewayInstant('-2 minutes', '123456')));
        $this->db->executeStatement("UPDATE payment_webhook SET received_at = '2026-01-02 09:00:00+00' WHERE gateway_event_id = ?", [$conflictId]);
        [$exit, $output] = $this->runApply();
        self::assertSame(0, $exit, $output);
        self::assertSame('captured_at_conflict', $this->acceptedRow($conflictId)['result']);

        [$otherPaymentId, $otherGatewayId] = $this->seedAttempt($seatIds, offered: false);
        // Проверяем обе части связи независимо: совпадения только одного ID недостаточно.
        foreach ([[$otherPaymentId, $gatewayPaymentId], [$paymentId, $otherGatewayId]] as [$localId, $externalId]) {
            $this->db->executeStatement(
                "INSERT INTO payment_webhook (id, payment_id, processing_status, result, event_type, gateway_event_id,
                    gateway_payment_id, payload_hash, raw_body, received_at)
                 SELECT gen_random_uuid(), ?, processing_status, result, event_type, gen_random_uuid()::text,
                    ?, payload_hash, raw_body, '2026-01-02 08:00:00+00'
                 FROM payment_webhook WHERE gateway_event_id IN (?, ?)",
                [$localId, $externalId, $canceledId, $successId],
            );
        }

        $facts = $read();
        self::assertSame($declined, $facts['failed']);
        self::assertNull($facts['created']['receivedAt']);
        self::assertNull($facts['pending']['receivedAt']);
        self::assertSame('pending', $facts['failed']['fromStatus']);
        self::assertSame('failed', $facts['succeeded']['fromStatus']);
        self::assertEquals(new \DateTimeImmutable('2026-01-02 10:00:00+00'), new \DateTimeImmutable($facts['failed']['receivedAt']));
        self::assertEquals(new \DateTimeImmutable('2026-01-02 11:00:00+00'), new \DateTimeImmutable($facts['succeeded']['receivedAt']));
        self::assertEquals(new \DateTimeImmutable($capturedAt), new \DateTimeImmutable($facts['succeeded']['capturedAt']));

        $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id = ?', [$successId]);
        self::assertSame(array_replace($facts['succeeded'], ['receivedAt' => null]), $read()['succeeded']);
        $this->db->executeStatement('DELETE FROM payment_webhook WHERE gateway_event_id = ?', [$canceledId]);
        self::assertSame(array_replace($facts['failed'], ['receivedAt' => null]), $read()['failed']);

        $this->db->executeStatement("UPDATE payment SET status = 'expired', webhook_received_at = '2026-01-02 07:00:00+00' WHERE id = ?", [$otherPaymentId]);
        $history = self::getContainer()->get(RegistrationTimeline::class)->page($admin, $seatIds[0], 'ru', 1, 100);
        $expired = array_values(array_filter($history->timeline,
            static fn (array $fact): bool => $otherPaymentId === $fact['operationId'] && 'expired' === $fact['toStatus'],
        ));
        self::assertCount(1, $expired);
        self::assertNull($expired[0]['receivedAt']);
    }

    #[TestDox('Сбой после начала перехода откатывает учёт, места, историю и письма')]
    public function testFailureAfterTransitionWorkRollsBackEverything(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds);
        $before = $this->paymentSnapshot($paymentId);

        // The block is installed after the accounting, confirmation, history and
        // participant letters of this transaction have really been written: only
        // a rolled-back transaction can leave nothing behind. The trigger is
        // scoped to this group's summary key and removed in finally.
        $probe = 'pay15_rollback_'.bin2hex(random_bytes(6));
        $summaryKey = $this->db->quote('registration-group:'.$this->groupId.':summary');
        $this->db->executeStatement(
            'CREATE FUNCTION '.$probe.'() RETURNS trigger LANGUAGE plpgsql AS $probe$'
            .' BEGIN IF NEW.deduplication_key = '.$summaryKey.' THEN RAISE EXCEPTION \'task 1.5 rollback probe\'; END IF; RETURN NEW; END $probe$',
        );
        try {
            $this->db->executeStatement(
                'CREATE TRIGGER '.$probe.' BEFORE INSERT ON email_delivery FOR EACH ROW EXECUTE FUNCTION '.$probe.'()',
            );
            $notificationId = $this->deliver($this->paymentNotification(
                'payment.succeeded',
                $paymentId,
                $gatewayPaymentId,
                $this->gatewayInstant('-2 minutes', '111111'),
            ));
            [$exitCode, $output] = $this->runApply();
        } finally {
            $this->db->executeStatement('DROP TRIGGER IF EXISTS '.$probe.' ON email_delivery');
            $this->db->executeStatement('DROP FUNCTION IF EXISTS '.$probe.'()');
        }

        self::assertSame(1, $exitCode);
        self::assertSame($before, $this->paymentSnapshot($paymentId), 'Учёт оплаты откатан');
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatSnapshot(), 'status'));
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->jobCount(), 'Ни одно письмо не сохранилось');

        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('failed', $accepted['processing_status'], (string) $output);
        $diagnostic = (string) $accepted['last_error'];
        // The separate failure update stores a class name only: no trigger text,
        // no SQL and no job key may leak into the inbox.
        self::assertMatchesRegularExpression(
            '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/',
            $diagnostic,
            'Диагностика — только имя класса исключения',
        );
        self::assertStringNotContainsString('registration-group:', $diagnostic);
        self::assertStringNotContainsString($probe, $diagnostic);
        self::assertNotNull($accepted['processed_at']);
        self::assertSame($paymentId, $accepted['payment_id']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function deferredReservationCases(): iterable
    {
        yield 'состав группы изменился после попытки' => ['changed-composition', 'deferred:composition_changed_requires_task_3_1'];
        yield 'в группе есть другая попытка, способная списать' => ['competing-attempt', 'deferred:competing_attempt_requires_task_3_2'];
    }

    #[DataProvider('deferredReservationCases')]
    #[TestDox('Отложенный результат не мешает подтвердить другую действующую бронь')]
    public function testOneDeferredNotificationDoesNotBlockAnotherReservation(string $case, string $expected): void
    {
        // Группа A остаётся отложенной из-за правила другой задачи (3.1 или 3.2),
        // группа B — обычная действующая бронь другого мероприятия.
        $dormantHold = $this->holdExpiresAt;
        $dormantSeats = $this->seedReservation(['Вера', 'Глеб'], $dormantHold);
        [$dormantPaymentId, $dormantGatewayId] = $this->seedAttempt($dormantSeats, $dormantHold);
        $capturedAt = $this->gatewayInstant('-2 minutes', '000001');
        if ('changed-composition' === $case) {
            $this->db->executeStatement('UPDATE registration_group SET payment_version = 2 WHERE id = ?', [$this->groupId]);
        } else {
            // Вторая попытка может списать деньги: выбор учитываемого успеха — 3.2.
            $this->seedAttempt($dormantSeats, $dormantHold, offered: false);
        }

        // Group B is an ordinary active reservation of another event.
        $secondEventId = $this->eventId.'-b';
        $this->eventIds[] = $secondEventId;
        $this->seedEvent($secondEventId, [
            'capacity' => 10,
            'priceAmountMinor' => 250000,
            'priceCurrency' => 'RUB',
            'startsAt' => (new \DateTimeImmutable('+30 days'))->format('Y-m-d H:i:sP'),
        ]);
        $secondGroupId = $this->seedGroup($secondEventId, $this->authorId);
        $secondSeats = $this->seedReservation(['Дина', 'Егор'], $this->holdExpiresAt, $secondEventId, $secondGroupId);
        [$secondPaymentId, $secondGatewayId] = $this->seedAttempt($secondSeats, $this->holdExpiresAt, $secondGroupId);

        $dormantBefore = $this->paymentSnapshot($dormantPaymentId);
        $dormantId = $this->deliver($this->paymentNotification('payment.succeeded', $dormantPaymentId, $dormantGatewayId, $capturedAt));
        $secondId = $this->deliver($this->paymentNotification(
            'payment.succeeded',
            $secondPaymentId,
            $secondGatewayId,
            $this->gatewayInstant('-2 minutes', '000002'),
            null,
            $secondGroupId,
        ));

        [$exitCode, $output] = $this->runApply();

        self::assertSame(0, $exitCode);
        self::assertStringContainsString('deferred', $output);
        self::assertStringContainsString('applied 1', $output);
        $deferred = $this->acceptedRow($dormantId);
        self::assertSame('received', $deferred['processing_status'], 'Результат остаётся в inbox');
        self::assertSame($expected, $deferred['result']);
        self::assertNull($deferred['processed_at']);
        // Money, seats and letters of the deferred result stay exactly as they were.
        self::assertSame($dormantBefore, $this->paymentSnapshot($dormantPaymentId));
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatSnapshot($this->groupId), 'status'));
        self::assertCount(0, $this->history());
        self::assertSame(0, $this->jobCount(), 'Письма отложенной брони не поставлены');

        // The unrelated reservation was confirmed in the same run, and the
        // deferred row does not keep the worker busy on the next one.
        self::assertSame('processed', $this->acceptedRow($secondId)['processing_status']);
        self::assertSame('confirmed_2_seats', $this->acceptedRow($secondId)['result']);
        self::assertSame(['confirmed', 'confirmed'], array_column($this->seatSnapshot($secondGroupId), 'status'));
        self::assertNotNull($this->paymentSnapshot($secondPaymentId)['accounted_at']);
        self::assertSame(3, $this->jobCount($secondEventId), 'Письма действующей брони поставлены');

        [$secondExit, $secondOutput] = $this->runApply();
        self::assertSame(0, $secondExit);
        self::assertStringContainsString('applied 0', $secondOutput);
        self::assertSame($expected, $this->acceptedRow($dormantId)['result']);
    }

    #[TestDox('Уведомление о возврате без сопоставленного внешнего refund.id остаётся durable и ждёт исполнителя')]
    public function testRefundResultWaitsForTheExternalRefundId(): void
    {
        $seatIds = $this->seedReservation(['Анна', 'Борис']);
        [$paymentId, $gatewayPaymentId] = $this->seedAttempt($seatIds);

        $notificationId = $this->deliver($this->notificationBody('refund.succeeded', [
            'id' => 'rf-'.$this->eventId,
            'payment_id' => $gatewayPaymentId,
            'status' => 'succeeded',
            'amount' => ['value' => '99.00', 'currency' => 'RUB'],
            'description' => 'Возврат',
            'created_at' => '2026-11-30T09:20:00.000Z',
        ]));
        $this->runApply();

        $accepted = $this->acceptedRow($notificationId);
        self::assertSame('received', $accepted['processing_status']);
        self::assertSame('deferred:refund_gateway_id_not_linked', $accepted['result']);
        self::assertSame($paymentId, $accepted['payment_id']);
        self::assertNull($accepted['processed_at']);
        self::assertSame('pending', $this->paymentSnapshot($paymentId)['status']);
        self::assertSame(['pending_payment', 'pending_payment'], array_column($this->seatSnapshot(), 'status'));
        self::assertSame(0, $this->jobCount());
    }

    /**
     * Seeds paid seats of one group with their saved price and original hold.
     *
     * @param list<string> $names
     *
     * @return list<string> seat ids in creation order
     */
    private function seedReservation(
        array $names,
        ?string $holdExpiresAt = null,
        ?string $eventId = null,
        ?string $groupId = null,
    ): array {
        $eventId ??= $this->eventId;
        $groupId ??= $this->groupId;
        $deadline = $holdExpiresAt ?? $this->holdExpiresAt;
        $this->db->executeStatement(
            'UPDATE registration_group SET hold_expires_at = ?, payment_version = 1 WHERE id = ?',
            [$deadline, $groupId],
        );
        $holdCreatedAt = (new \DateTimeImmutable($deadline))->sub(new \DateInterval('PT15M'))->format('Y-m-d H:i:sP');
        $seatIds = [];
        foreach ($names as $index => $name) {
            $seatId = $this->seedSeat($eventId, 'pay-apply-seat-'.$index.'-'.$eventId.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdCreatedAt' => $holdCreatedAt,
                'holdExpiresAt' => $deadline,
                'groupId' => $groupId,
            ]);
            // Места одной транзакции иначе имеют одинаковое created_at и идут в случайном порядке.
            $this->db->executeStatement(
                "UPDATE registration SET price_amount_minor = 9900, price_currency = 'RUB', participant_name_snapshot = ?,
                     created_at = now() - (?::int * interval '1 second') WHERE id = ?",
                [$name, count($names) - $index, $seatId],
            );
            $seatIds[] = $seatId;
        }

        return $seatIds;
    }

    /**
     * Seeds one pending gateway attempt with its immutable seat breakdown.
     *
     * @param list<string> $seatIds
     *
     * @return array{string, string} attempt id and external gateway payment id
     */
    private function seedAttempt(
        array $seatIds,
        ?string $holdExpiresAt = null,
        ?string $groupId = null,
        bool $offered = true,
    ): array {
        $groupId ??= $this->groupId;
        $deadline = $holdExpiresAt ?? $this->holdExpiresAt;
        $paymentId = $this->uuid();
        $gatewayPaymentId = 'gw-apply-'.$this->eventId.'-'.bin2hex(random_bytes(4));
        $amountMinor = 9900 * count($seatIds);
        $attemptNumber = 1 + (int) $this->db->fetchOne('SELECT COALESCE(MAX(attempt_number), 0) FROM payment WHERE group_id = ?', [$groupId]);
        $requestBody = json_encode([
            'amount' => ['value' => $this->money($amountMinor), 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => '1',
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->db->executeStatement(
            "INSERT INTO payment (id, group_id, payment_version, attempt_number, hold_expires_at, amount_minor, currency,
                                  idempotency_key, request_body, created_at, updated_at, status, offered, review_status,
                                  gateway_payment_id, redirect_url)
             VALUES (?, ?, 1, ?, ?, ?, 'RUB', ?, convert_to(?, 'UTF8'), now(), now(), 'pending', ?,
                     'not_required', ?, ?)",
            [
                $paymentId,
                $groupId,
                $attemptNumber,
                $deadline,
                $amountMinor,
                'eh-'.bin2hex(random_bytes(8)),
                $requestBody,
                $offered ? 'true' : 'false',
                $gatewayPaymentId,
                'http://gateway.test/pay/'.$gatewayPaymentId,
            ],
        );
        foreach ($seatIds as $seatId) {
            $this->db->executeStatement(
                'INSERT INTO payment_breakdown (id, price_amount_minor, payment_id, registration_id) VALUES (gen_random_uuid(), 9900, ?, ?)',
                [$paymentId, $seatId],
            );
        }

        return [$paymentId, $gatewayPaymentId];
    }

    /** Builds a signed notification about one payment attempt. */
    private function paymentNotification(
        string $event,
        string $paymentId,
        string $gatewayPaymentId,
        ?string $capturedAt = null,
        ?string $amount = null,
        ?string $groupId = null,
    ): string {
        $object = [
            'id' => $gatewayPaymentId,
            'status' => 'payment.canceled' === $event ? 'canceled' : 'succeeded',
            'paid' => 'payment.canceled' !== $event,
            'amount' => ['value' => $amount ?? '198.00', 'currency' => 'RUB'],
            'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
            'description' => 'Оплата заявки — Митап',
            'metadata' => [
                'order_id' => $groupId ?? $this->groupId,
                'payment_attempt_id' => $paymentId,
                'payment_version' => '1',
            ],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$gatewayPaymentId],
            'created_at' => '2026-11-30T09:00:00.123Z',
            'expires_at' => '2026-11-30T10:00:00.123Z',
            'test' => true,
        ];
        if ('payment.canceled' === $event) {
            $object['cancellation_details'] = ['party' => 'payer', 'reason' => 'canceled_by_payer'];
        } else {
            $object['captured_at'] = $capturedAt;
        }

        return $this->notificationBody($event, $object);
    }

    /** @param array<string, mixed> $object */
    private function notificationBody(string $event, array $object): string
    {
        return json_encode([
            'id' => 'wh-'.$this->eventId.'-'.bin2hex(random_bytes(4)),
            'type' => 'notification',
            'event' => $event,
            'created_at' => '2026-11-30T09:10:00.000Z',
            'object' => $object,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Posts one delivery the way the gateway double does and returns its id. */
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

    /** @return array{int, string} exit code and output of one worker batch */
    private function runApply(): array
    {
        // The worker is an invokable #[AsCommand] service, so the container holds
        // the plain service while the framework registers a wrapped console
        // command under the command name. Resolve it through the console
        // application of the booted kernel, as the other worker tests do, so the
        // options declared on __invoke are available.
        $application = new Application(self::$kernel);
        self::assertTrue($application->has(self::APPLY_COMMAND), 'Команда worker зарегистрирована');
        $tester = new CommandTester($application->find(self::APPLY_COMMAND));
        $exitCode = $tester->execute(['--once' => true, '--limit' => 10]);

        return [$exitCode, $tester->getDisplay()];
    }

    /** @return array<string, mixed> */
    private function paymentSnapshot(string $paymentId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT status, offered, amount_minor::text AS amount_minor, currency,
                    to_char(captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS captured_at,
                    accounted_at::text AS accounted_at, webhook_received_at::text AS webhook_received_at,
                    redirect_url, review_status, review_reason
             FROM payment WHERE id = ?",
            [$paymentId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function seatSnapshot(?string $groupId = null): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id::text AS id, status, price_amount_minor::text AS price_amount_minor, price_currency,
                    hold_created_at::text AS hold_created_at, hold_expires_at::text AS hold_expires_at,
                    created_at::text AS created_at, confirmed_at::text AS confirmed_at
             FROM registration WHERE group_id = ? ORDER BY created_at, id',
            [$groupId ?? $this->groupId],
        );
    }

    /** @return list<array{from: string, to: string}> */
    private function history(): array
    {
        return array_map(static fn (array $row): array => ['from' => (string) $row['from_status'], 'to' => (string) $row['to_status']], $this->db->fetchAllAssociative(
            'SELECT h.from_status, h.to_status FROM registration_history h
             JOIN registration r ON r.id = h.registration_id
             WHERE r.group_id = ? ORDER BY h.occurred_at, h.registration_id',
            [$this->groupId],
        ));
    }

    private function jobCount(?string $eventId = null): int
    {
        $eventId ??= $this->eventId;

        return (int) $this->db->fetchOne(
            "SELECT count(*) FROM email_delivery WHERE deduplication_key IN (SELECT 'registration:' || r.id || ':confirmed' FROM registration r WHERE r.event_id = ?)
                OR deduplication_key IN (SELECT 'registration-group:' || g.id || ':summary' FROM registration_group g WHERE g.event_id = ?)",
            [$eventId, $eventId],
        );
    }

    /**
     * The existing durable letters: one per participant and one summary for the
     * representative, with the saved names and the current event snapshot.
     *
     * @param list<string> $seatIds
     */
    private function assertConfirmationJobs(array $seatIds): void
    {
        $jobs = $this->db->fetchAllAssociative(
            'SELECT deduplication_key, recipient_email, template, payload::text AS payload, status
             FROM email_delivery WHERE deduplication_key IN (?, ?)',
            ['registration:'.$seatIds[0].':confirmed', 'registration-group:'.$this->groupId.':summary'],
        );
        self::assertCount(2, $jobs);
        $byKey = [];
        foreach ($jobs as $job) {
            $byKey[(string) $job['deduplication_key']] = $job;
        }
        $participantJob = $byKey['registration:'.$seatIds[0].':confirmed'] ?? null;
        $summaryJob = $byKey['registration-group:'.$this->groupId.':summary'] ?? null;
        self::assertIsArray($participantJob);
        self::assertIsArray($summaryJob);

        self::assertSame('registration_confirmed', $participantJob['template']);
        $participant = json_decode((string) $participantJob['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('pay-apply-seat-0-'.$this->eventId.'@example.org', $participantJob['recipient_email']);
        self::assertSame('Анна', $participant['participant_name']);
        self::assertSame($seatIds[0], $participant['registration_id']);
        self::assertSame($this->groupId, $participant['group_id']);
        self::assertSame($this->eventId, $participant['event_id']);
        self::assertSame('Митап', $participant['event_title']);
        self::assertSame($this->eventStartsAt(), $participant['starts_at']);
        self::assertSame('Europe/Moscow', $participant['timezone']);
        self::assertSame('pending', $participantJob['status'], 'Письмо отправляет существующий почтовый worker');

        self::assertSame('registration_group_summary', $summaryJob['template']);
        self::assertSame('pay-apply-author-'.$this->eventId.'@example.org', $summaryJob['recipient_email']);
        $summary = json_decode((string) $summaryJob['payload'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['Анна', 'Борис'], $summary['participant_names']);
        self::assertSame('Митап', $summary['event_title']);
        self::assertSame($this->eventStartsAt(), $summary['starts_at']);
        self::assertSame('Europe/Moscow', $summary['timezone']);
    }

    private function eventStartsAt(): string
    {
        return (new \DateTimeImmutable((string) $this->db->fetchOne(
            'SELECT starts_at::text FROM event_content WHERE source_id = ?',
            [$this->eventId],
        )))->format(\DateTimeInterface::ATOM);
    }

    /** @return array<string, mixed> */
    private function acceptedRow(string $notificationId): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT processing_status, result, last_error, processed_at::text AS processed_at, payment_id::text AS payment_id,
                    event_type
             FROM payment_webhook WHERE gateway_event_id = ?",
            [$notificationId],
        );
        self::assertIsArray($row, 'Уведомление '.$notificationId.' не сохранено');

        return $row;
    }

    private function gatewayPaymentId(string $paymentId): string
    {
        return (string) $this->db->fetchOne('SELECT gateway_payment_id FROM payment WHERE id = ?', [$paymentId]);
    }

    /**
     * An absolute gateway instant in UTC with its own fractional second.
     *
     * It must not inherit the machine timezone: the appended offset is part of
     * the signed document, so a local-time string would silently move the
     * capture instant and change which rule applies.
     */
    private function gatewayInstant(string $moment, string $fraction): string
    {
        return (new \DateTimeImmutable($moment, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s').'.'.$fraction.'Z';
    }

    /** The instant as the database must keep it, in UTC with microseconds. */
    private function expectedUtc(string $capturedAt): string
    {
        return (new \DateTimeImmutable($capturedAt))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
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

    /** Creates a Bearer session for the given participant. */
    private function session(string $userId): string
    {
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$userId, hash('sha256', $token)],
        );

        return $token;
    }

    /** The gateway double answer used by the creation call: a pending payment. */
    private function useGateway(): void
    {
        $this->gatewayRequests = [];
        $this->gateway = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertFalse($this->db->isTransactionActive(), 'Шлюз нельзя вызывать внутри транзакции');
            $this->gatewayRequests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $body = json_decode((string) ($options['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            $id = 'gw-created-'.$this->eventId.'-'.count($this->gatewayRequests);

            return new MockResponse(json_encode([
                'id' => $id,
                'status' => 'pending',
                'paid' => false,
                'amount' => $body['amount'],
                'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
                'description' => $body['description'],
                'metadata' => $body['metadata'],
                'confirmation' => ['type' => 'redirect', 'confirmation_url' => 'http://gateway.test/pay/'.$id],
                'created_at' => '2026-11-30T09:00:00Z',
                'expires_at' => '2026-11-30T10:00:00Z',
                'test' => true,
            ], JSON_THROW_ON_ERROR), ['http_code' => 200, 'response_headers' => ['content-type' => 'application/json']]);
        });
        self::getContainer()->set('http_client', $this->gateway);
    }

    private function postPayment(string $clientKey, int $paymentVersion): void
    {
        $this->client->jsonRequest(
            'POST',
            '/api/v1/registration-groups/'.$this->groupId.'/payments',
            ['paymentVersion' => $paymentVersion],
            ['HTTP_IDEMPOTENCY_KEY' => $clientKey],
        );
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);
        $document = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
